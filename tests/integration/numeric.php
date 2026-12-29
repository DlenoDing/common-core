<?php

declare(strict_types=1);

use Dleno\CommonCore\Listener\Db\FetchModeListener;
use Dleno\CommonCore\Model\BaseModel;
use Dleno\CommonCore\Model\NumericBuilder;
use Hyperf\Database\Connection;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Events\Event;
use Hyperf\Database\Model\SoftDeletes;
use Hyperf\DbConnection\Db;
use Psr\EventDispatcher\EventDispatcherInterface;

require __DIR__ . '/bootstrap.php';

$container->set(EventDispatcherInterface::class, new class implements EventDispatcherInterface {
    public function dispatch(object $event): object
    {
        (new FetchModeListener())->process($event);
        if ($event instanceof Event) {
            $event->handle();
        }
        return $event;
    }
});

class Ledger extends BaseModel
{
    protected ?string $table = 'qty';
    protected ?string $connection = 'tenant';
    protected string $primaryKey = 'log_id';
    protected array $guarded = [];
    protected $splitMode = self::SPLIT_MODE_NUM_AUTO;
    protected $splitMaxNum = 10000;

    public function children()
    {
        return $this->hasMany(self::class, 'n', 'log_id');
    }

    public function created(): void
    {
        if ($this->note === 'event') {
            check($this->getTable('') === 'qty@000002', 'created observed wrong table');
            $this->note = 'done';
            $this->save();
        }
    }
}

class TrashedLedger extends Ledger { use SoftDeletes; }
class MonthlyLedger extends TrashedLedger
{
    protected ?string $table = 'monthly_qty';
    protected $splitMode = self::SPLIT_MODE_MONTH;
}
class TimedLedger extends TrashedLedger { protected ?string $table = 'timed_qty'; public bool $timestamps = true; }
class OldLedger extends BaseModel
{
    protected ?string $table = 'old_qty';
    protected ?string $connection = 'tenant';
    protected string $primaryKey = 'log_id';
    protected $splitMode = self::SPLIT_MODE_NUM_AUTO;
}
class BrokenLedger extends Ledger { protected ?string $table = 'bad_qty'; }
class Work extends Ledger { protected ?string $table = 'work_qty'; protected $splitMaxNum = 5; }
class LiveLedger extends Work { protected ?string $table = 'live_qty'; }
class WarmLedger extends Work { protected ?string $table = 'warm_qty'; }
class TimeoutLedger extends Work { protected ?string $table = 'timeout_qty'; }
class TxLedger extends Work { protected ?string $table = 'tx_qty'; }
class ResetLedger extends Work { protected ?string $table = 'reset_qty'; }
class ReadFirstLedger extends Work { protected ?string $table = 'read_qty'; }
class LockFirstLedger extends Work { protected ?string $table = 'lock_qty'; }
class RaceLedger extends Work { protected ?string $table = 'race_qty'; }
class RaceBatch extends Work { protected ?string $table = 'batch_qty'; }
class ReferenceRow extends Ledger
{
    protected ?string $table = 'qty_ref';
    protected $splitMode = self::SPLIT_MODE_NO;
    public function entry()
    {
        return $this->belongsTo(Ledger::class, 'n', 'log_id');
    }
}

function rows(int $count, string $prefix): array
{
    return array_map(fn ($i) => ['note' => $prefix . $i], range(1, $count));
}

function physical(string $table): array
{
    $db = Db::connection('tenant');
    $list = [];
    foreach ($db->select("SHOW TABLES LIKE 'p\\_$table@%'") as $row) {
        $name = current($row);
        $list[$name] = array_map('intval', array_values($db->selectOne(
            "SELECT COUNT(*), MIN(log_id), MAX(log_id), COUNT(DISTINCT note) FROM `$name`"
        )));
    }
    return $list;
}

function checkBatchRace($db): void
{
    // 第二表再次争抢时，越界批次回滚会消耗自增号，不能假定每张表都写满。
    $tables = physical('batch_qty');
    check(array_keys($tables) === ['p_batch_qty@000001', 'p_batch_qty@000002', 'p_batch_qty@000003']
        && $tables['p_batch_qty@000001'] === [5, 1, 5, 5], 'batch race tables');
    $notes = [];
    foreach (array_keys($tables) as $index => $table) {
        foreach ($db->select("SELECT log_id, note FROM `$table`") as $row) {
            $id = $row['log_id'];
            check($id > 0 && intdiv($id - 1, 5) === $index && !isset($notes[$id]), "invalid batch ID $id in $table");
            $notes[$id] = $row['note'];
        }
    }
    $expected = array_column(array_merge(rows(2, 'prior-'), rows(5, '1-'), rows(5, '2-')), 'note');
    sort($expected);
    sort($notes);
    check($notes === $expected, 'missing or duplicated batch rows');
}

function checkRollover(): void
{
    check(OldLedger::findById(3000000)?->note === 'legacy', 'legacy tail');
    $active = $peak = 0;
    Connection::beforeExecuting(function ($sql) use (&$active, &$peak) {
        if (str_contains($sql, 'GET_LOCK(')) {
            // 放大同时进入建表的窗口，只限制同时申请数，不限制串行复查次数。
            $peak = max($peak, ++$active);
            usleep(50000);
            --$active;
        }
    });
    try {
        $ids = Hyperf\Coroutine\parallel(array_map(
            fn ($i) => fn () => OldLedger::query()->insertGetId(['note' => "new-$i"]), range(1, 10)
        ));
    } finally {
        Connection::clearBeforeExecutingCallbacks();
    }
    sort($ids);
    check($peak === 1 && $ids === range(3000001, 3000010) && OldLedger::tableName() === 'old_qty@00002'
        && OldLedger::query()->count() === 10, "legacy rollover, peak DDL requests: $peak");
    echo "numeric: 10 concurrent writers, peak DDL requests $peak\n";
}

function checkRouting($db): void
{
    $ids = [1, 10001];
    foreach ([
        Ledger::query()->whereKey($ids)->whereNone(['n'], '=', 99),
        Ledger::query('x')->whereIn('x.LOG_ID', $ids),
    ] as $q) {
        $db->beginTransaction();
        check((clone $q)->orderBy('log_id')->get()->pluck('log_id')->all() === $ids, 'missed historical key');
        check($q->increment('n') === 2 && $q->delete() === 2, 'missed historical write');
        $db->rollBack();
    }
    check(Ledger::query()->whereNone(['log_id'], '=', 10001)->where('LOG_ID', 1)->count() === 1, 'negated key');
    check(Ledger::query()->whereKey(1)->orWhere('log_id', 20001)->count() === 1, 'top-level OR');
    check(Ledger::query()->whereKey(1)->orWhereNone(['n'], '=', 99)->count() === 3, 'top-level OR NOT');
    foreach ([Work::query(), Ledger::query('x')->whereKey(975310000), Ledger::query()->whereKey([])] as $q) {
        check($q->get()->isEmpty() && $q->count() === 0, 'missing shard detail');
        $q->selectRaw('COUNT(*) AS total, SUM(n) AS amount');
        $empty = ['total' => 0, 'amount' => null];
        check((clone $q)->first()?->toArray() === $empty && $q->get()->toArray() === [$empty]
            && array_map(fn ($row) => $row->toArray(), iterator_to_array($q->cursor())) === [$empty], 'empty aggregate');
        check($q->groupBy('n')->get()->isEmpty(), 'empty grouped aggregate');
    }
    check(!physical('work_qty') && count(physical('qty')) === 3, 'aggregate created a shard');
    foreach ([Work::query(), Ledger::query()->whereKey(975310000)] as $q) {
        $q->unionAll(Ledger::query()->whereKey($ids))->orderByDesc('log_id');
        $page = (clone $q)->pager(['*'], 10, 1);
        check((clone $q)->first()?->log_id === 10001 && (clone $q)->get()->pluck('log_id')->all() === [10001, 1]
            && array_column(iterator_to_array((clone $q)->cursor()), 'log_id') === [10001, 1]
            && $page['pager']['itemTotal'] === 2 && array_column($page['list'], 'log_id') === [10001, 1], 'empty UNION head');
    }
    $q = Ledger::query()->select('log_id')->whereKey([1, 10001])->groupBy('log_id')->orderBy('log_id')->limit(1)
        ->unionAll(Ledger::query()->select('log_id')->whereKey(1));
    check((clone $q)->groupCount() === 2 && (clone $q)->pager(['*'], 5, 1)['pager']['itemTotal'] === 2
        && $q->paginate(5, ['*'], 'page', 1)->total() === 2, 'UNION count across shards');
    $q = Ledger::query()->whereKey(1)->unionAll(Ledger::query()->whereKey(10001));
    check($q->orderByDesc('log_id')->first()?->getTable('') === 'qty@000002', 'UNION model table');
    $shows = 0;
    Connection::beforeExecuting(function ($sql) use (&$shows) {
        $shows += str_starts_with($sql, 'SHOW TABLES');
    });
    check(Ledger::query()->whereKey(range(1000000, 10990000, 10000))->get()->isEmpty() && $shows === 1, 'repeated tail lookup');
    $shows = 0;
    $page = Ledger::query()->select('log_id')->groupBy('log_id')->pager(['*'], 1, 1);
    check($shows === 2 && count($page['list']) === 1, 'one tail lookup per count and list');
    Connection::clearBeforeExecutingCallbacks();
    echo "numeric: negative predicates, key case, UNION first/get/cursor/pager and 1000 missing shards OK\n";
}

function checkWriteLimits($db): void
{
    $db->beginTransaction();
    ReferenceRow::query()->insert(['n' => 2]);
    $joined = Ledger::withTable('000001')->join('qty_ref as r', 'r.n', '=', 'qty@000001.log_id');
    check((clone $joined)->count() === 2, 'joined delete setup');
    check((clone $joined)->limit(0)->delete() === 0, 'zero joined limit');
    rejected(fn () => (clone $joined)->offset(1)->limit(1)->delete());
    rejected(fn () => Ledger::query('e')->whereKey([1, 10001])->join('qty_ref as r', 'r.n', '=', 'e.log_id')->limit(1)->delete());
    $union = (clone $joined)->select('qty@000001.*')->unionAll(Ledger::withTable('000002'));
    rejected(fn () => (clone $union)->limit(1)->delete());
    rejected(fn () => (clone $union)->update(['n' => 99]));
    check($union->orderBy('log_id')->forPage(2, 1)->get()->first()?->log_id === 2, 'second UNION page');
    rejected(fn () => $union->update(['n' => 99]));

    $page = Ledger::withTable('000001')->whereKey([1, 2])->orderBy('log_id');
    check($page->pager(['*'], 1, 2)['list'][0]['log_id'] === 2, 'second page');
    rejected(fn () => $page->update(['n' => 99]));
    rejected(fn () => $page->delete());
    rejected(fn () => TrashedLedger::withTable('000001')->offset(1)->delete());
    rejected(fn () => TrashedLedger::query('e')->whereKey([1, 2])->having('e.log_id', '=', 2)->delete());
    rejected(fn () => Ledger::query()->whereKey([1, 10001])->groupBy('log_id')->havingRaw('MAX(n) > 0')->update(['n' => 99]));
    rejected(fn () => Ledger::query()->whereKey([1, 10001])->offset(1)->increment('n'));
    rejected(fn () => Ledger::query()->whereKey([1, 10001])->offset(0)->increment('n'));
    check(Ledger::withTable('975310')->offset(1)->delete() === 0, 'missing shard');

    $aliased = Ledger::query('e')->whereKey([1, 2])
        ->join('qty_ref as r', fn ($join) => $join->on('r.n', '=', 'e.log_id')->where('r.n', '>', 0));
    rejected(fn () => (clone $aliased)->groupBy('e.log_id')->havingRaw('COUNT(*) > 1')->incrementEach(['n' => 1]));
    check((clone $aliased)->selectRaw('p_r.n + ? as n', [9])->orderByDesc('n')->limit(1)->delete() === 1
        && Ledger::findById(1) && !Ledger::findById(2), 'limited alias deleted wrong row');
    check($joined->limit(1)->forceDelete() === 1, 'limited joined force delete');
    check(Ledger::withTable('000001')->whereKey([3, 4])->orderBy('log_id')->offset(0)->limit(1)->delete() === 1, 'single delete');
    check($db->table('qty@000001')->whereIn('log_id', [1, 2, 3, 4])->pluck('log_id')->all() === [4], 'wrong rows deleted');
    check(ReferenceRow::query()->count() === 3, 'deleted joined table');
    $db->rollBack();

    $db->beginTransaction();
    ReferenceRow::query()->insert([['n' => 1], ['n' => 2]]);
    check((clone $aliased)->orderBy('e.log_id')->limit(2)->delete() === 1 && Ledger::findById(2), 'duplicate matches');
    check((clone $aliased)->orderBy('r.n')->delete() === 1 && ReferenceRow::query()->count() === 4, 'unlimited alias delete');
    check(Ledger::query()->whereKey([3, 4])->orderByDesc('log_id')->limit(1)->delete() === 1
        && Ledger::findById(3) && !Ledger::findById(4), 'implicit alias limit');
    $db->rollBack();

    $db->beginTransaction();
    ReferenceRow::query()->insert([['n' => 1], ['n' => 2]]);
    check($aliased->selectRaw('COUNT(*) as total')->groupBy('e.log_id')->having('total', '>', 1)->delete() === 1
        && Ledger::findById(2), 'joined HAVING ignored');
    check(Ledger::withTable('000001')->whereKey([3, 4])->groupBy('log_id')->havingRaw('MAX(log_id) > ?', [3])->delete() === 1
        && Ledger::findById(3), 'single HAVING ignored');
    $db->rollBack();
}

function checkTransactions($db, $peer): void
{
    // 选表与当前读都不应让下一次普通查询读到旧快照。
    foreach ([
        fn () => Ledger::query()->where('note', 'b10000')->lockForUpdate()->first()?->log_id === 20001,
        fn () => Ledger::query()->whereKey([1, 975310000])->sharedLock()->first()?->log_id === 1,
        fn () => Ledger::query()->where('note', 'b10000')->update(['n' => 42]) === 1,
        fn () => Ledger::query()->where('note', 'b10000')->delete() === 1,
    ] as $i => $action) {
        $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->beginTransaction();
        check($action(), "current read $i");
        $peer->table('qty_ref')->insert(['note' => "committed-$i"]);
        check($db->table('qty_ref')->where('note', "committed-$i")->exists(), "premature snapshot $i");
        $db->rollBack();
    }

    TimeoutLedger::query()->insert(rows(4, 'before-'));
    $db->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $peer->beginTransaction();
    $peer->table('qty@000002')->where('log_id', 10001)->lockForUpdate()->first();
    Connection::beforeExecuting(function ($sql) use ($peer) {
        if (str_starts_with($sql, 'insert into `p_timeout_qty@000002`')) {
            $peer->table('timeout_qty@000002')->where('log_id', 6)->lockForUpdate()->get();
        }
    });
    foreach ([
        'update' => fn () => Ledger::query()->whereKey([1, 10001])->update(['n' => 42]),
        'delete' => fn () => Ledger::query()->whereKey([1, 10001])->delete(),
        'insert' => fn () => TimeoutLedger::query()->insert(rows(2, 'batch-')),
    ] as $kind => $write) {
        $db->transaction(function () use ($db, $kind, $write) {
            $db->table('qty_ref')->insert(['note' => "outer-$kind"]);
            try {
                $write();
                throw new RuntimeException("Expected 1205 on $kind");
            } catch (QueryException $e) {
                check($e->errorInfo[1] === 1205 && $db->transactionLevel() === 1, $e->getMessage());
            }
        });
        check(Ledger::findById(1)?->n === 10 && TimeoutLedger::findById(5) === null, "partial $kind");
    }
    Connection::clearBeforeExecutingCallbacks();
    $peer->rollBack();
    $db->statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
    check($peer->table('qty_ref')->where('note', 'like', 'outer-%')->count() === 3, 'lost outer work after 1205');
    echo "numeric: RR locks/update/delete and nested 1205 update/delete/insert OK\n";
}

Swoole\Coroutine\run(function () use ($argv, $config) {
    $db = Db::connection('tenant');
    $case = $argv[1];
    if (str_starts_with($case, 'race-')) {
        // 两个进程都已选中第一张表才放行 INSERT，确定性地争用最后一个/三个号位。
        [, $kind, $worker] = explode('-', $case);
        $table = $kind === 'single' ? 'race_qty' : 'batch_qty';
        Connection::beforeExecuting(function ($sql) use ($table, $worker) {
            if (str_starts_with($sql, "insert into `p_$table@000001`")) {
                touch("/tmp/$table-$worker");
                $other = 3 - $worker;
                $end = microtime(true) + 8;
                while (!file_exists("/tmp/$table-$other")) {
                    check(microtime(true) < $end, 'race barrier timed out');
                    usleep(10000);
                }
            }
        });
        $db->transaction(function () use ($db, $case, $kind, $worker) {
            $db->table('qty_ref')->insert(['note' => $case]);
            if ($kind === 'single') {
                $entry = RaceLedger::query()->create(['note' => $case]);
                check(in_array($entry->getKey(), [5, 6], true), 'concurrent create ID');
            } else {
                check(RaceBatch::query()->insert(rows(5, "$worker-")), 'concurrent batch');
            }
        });
        check(file_exists("/tmp/$table-$worker"), 'did not contend for table tail');
        echo "$case OK\n";
        return;
    }
    if ($case === 'hold') {
        $stale = LiveLedger::on('tenant');
        $config->set('databases.pinned', $config->get('databases.tenant'));
        check($stale->count() === 4 && LiveLedger::on('pinned')->count() === 4
            && WarmLedger::query()->count() === 4, 'expected first live shard');
        touch('/tmp/holding');
        while (!file_exists('/tmp/advanced')) {
            usleep(10000);
        }
        check($stale->insertGetId(['note' => 'held']) === 12, 'old builder appended to a closed table');
        check($stale->count() === 2 && $stale->find(6)->note === 'advance-2', 'stale query');
        // pinned 的末表缓存仍是第一表，不能靠写前先读第三表才成功。
        check(LiveLedger::withTable('000003', 'pinned')->insertGetId(['note' => 'pinned']) === 13, 'stale explicit shard');
        check(LiveLedger::on('pinned', null, 11)->create(['note' => 'created'])->getKey() === 14, 'pinned create');
        rejected(fn () => LiveLedger::withTable('000002', 'pinned')->insert(['note' => 'closed']));
        rejected(fn () => LiveLedger::withTable('000004', 'pinned')->insert(['note' => 'missing']));
        echo "numeric: automatic and explicit writers across two rollovers OK\n";
        touch('/tmp/warm');
        while (!file_exists('/tmp/reconnected')) {
            usleep(10000);
        }
        $db->reconnect();
        check(WarmLedger::query()->insertGetId(['note' => 'after']) === 7 && WarmLedger::findById(5) === null, 'reopened old shard');
        echo "numeric: same PHP after MySQL restart, closed shard not reused OK\n";
        return;
    }
    if ($case === 'advance') {
        LiveLedger::query()->insert(rows(7, 'advance-'));
        check(LiveLedger::deleteById(5) === 1, 'delete old tail');
        WarmLedger::query()->insert(rows(2, 'warm-'));
        check(WarmLedger::deleteById(5) === 1, 'delete warm tail');
        touch('/tmp/advanced');
        return;
    }
    if ($case === 'verify') {
        check(physical('race_qty') === ['p_race_qty@000001' => [5, 1, 5, 5], 'p_race_qty@000002' => [1, 6, 6, 1]], 'race rows');
        checkBatchRace($db);
        check($db->table('qty_ref')->where('note', 'like', 'race-%')->orderBy('note')->pluck('note')->all()
            === ['race-batch-1', 'race-batch-2', 'race-single-1', 'race-single-2'], 'lost outer work');
        check(Ledger::query()->insertGetId(['note' => 'restart']) === 20004, 'new process did not resume tail');
        echo "numeric: two-process contention, outer transactions and cold recovery OK\n";
        return;
    }
    if ($case === 'restart') {
        // 5.7 重启后空末表可能从 1 开始。两种事务各用一张尚未恢复的表。
        $mysql57 = str_starts_with($db->scalar('SELECT VERSION()'), '5.7.');
        foreach ([ReadFirstLedger::class, LockFirstLedger::class] as $class) {
            if ($mysql57) {
                $next = $db->scalar('SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                    ['p_' . $class::tableName()]);
                check((int) $next === 1, 'expected AUTO_INCREMENT reset after MySQL 5.7 restart');
            }
            $class::query()->prepareForInsert();
            $db->transaction(function () use ($class) {
                $query = $class::query()->whereKey(6);
                if ($class === LockFirstLedger::class) {
                    $query->lockForUpdate();
                }
                check($query->first() === null, 'expected empty tail');
                check($class::query()->insertGetId(['note' => 'new']) === 6, 'wrong tail start');
            });
            check($class::findById(6)?->note === 'new', 'prepared insert missing');
        }
        echo "numeric: prepared empty tails after restart, read and lock before insert OK\n";
        $locks = 0;
        Connection::beforeExecuting(function ($sql) use (&$locks) {
            $locks += str_contains($sql, 'GET_LOCK(');
        });
        $reads = Hyperf\Coroutine\parallel(array_fill(0, 10, fn () => Ledger::findById(1)?->getKey()));
        Connection::clearBeforeExecutingCallbacks();
        check($locks === 1 && array_values($reads) === array_fill(0, 10, 1), 'repeated shard initialization');
        $work = [];
        for ($i = 0; $i < 10; ++$i) {
            $work[] = fn () => ResetLedger::query()->insertGetId(['note' => "after-$i"]);
        }
        $ids = Hyperf\Coroutine\parallel($work);
        sort($ids);
        check(count(array_unique($ids)) === 10 && min($ids) >= 6 && max($ids) <= 16, json_encode($ids));
        foreach ($ids as $id) {
            check(ResetLedger::findById($id)?->getKey() === $id, "missing $id after restart");
        }
        echo 'numeric: MySQL restart, empty tail and 10 writers ' . json_encode($ids) . "\n";
        return;
    }

    check($case === 'setup', 'unexpected test case');
    check((new ReflectionClass(NumericBuilder::class))->getFileName() === '/app/src/Model/NumericBuilder.php', 'wrong source');
    foreach (['qty', 'qty_ref', 'old_qty', 'bad_qty', 'work_qty', 'reset_qty', 'race_qty', 'batch_qty', 'timed_qty',
        'live_qty', 'warm_qty', 'timeout_qty', 'tx_qty', 'read_qty', 'lock_qty', 'monthly_qty'] as $name) {
        $db->statement("CREATE TABLE `p_$name` (log_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY COMMENT '主键',
            note VARCHAR(64) UNIQUE, n INT NOT NULL DEFAULT 0, deleted_time DATETIME NULL, created_at DATETIME NULL, updated_at DATETIME NULL) ENGINE=InnoDB");
    }
    $month = MonthlyLedger::withTable('2020-01');
    $key = $month->insertGetId(['note' => 'soft']);
    check($month->find($key)->forceDelete() && !$month->withTrashed()->exists(), 'force delete after scoped find');
    $config->set('databases.writer', [
        'read' => ['host' => '127.0.0.1', 'port' => 1], 'write' => ['host' => 'mysql'],
    ] + $config->get('databases.tenant'));
    $timed = TimedLedger::query('a')->create(['note' => 'timed', 'n' => 1]);
    check($timed->increment('n') === 1 && $timed->delete() && $timed->restore() && $timed->fresh()->n === 2, 'timestamp alias');
    $stale = new Ledger(['note' => 'event']);
    check(Ledger::findById(975310000) === null && !Ledger::query()->exists() && Ledger::query()->count() === 0, 'empty');
    check(Ledger::updateById(9, ['n' => 1]) === 0 && Ledger::deleteById(9) === 0, 'empty mutation');
    check(Ledger::withTable('975310')->get()->isEmpty() && !physical('qty'), 'read created phantom table');
    rejected(fn () => Ledger::tableName());
    rejected(fn () => Ledger::withTable('000003')->insert(['note' => 'jump']));
    rejected(fn () => Ledger::query()->insert(['LOG_ID' => 42, 'note' => 'explicit']));
    check(Ledger::query('x')->insertGetId(['note' => 'first']) === 1, 'first id');
    $reusable = Ledger::on('tenant');
    check($reusable->insert(rows(9999, 'a')), 'fill first table');
    check(physical('qty') === ['p_qty@000001' => [10000, 1, 10000, 10000]], 'early table');
    check($stale->save() && $stale->getKey() === 10001 && $stale->fresh()->note === 'done', 'stale model or created');
    check($reusable->insert(rows(10002, 'b')), 'cross-table batch');
    check(physical('qty') === ['p_qty@000001' => [10000, 1, 10000, 10000], 'p_qty@000002' => [10000, 10001, 20000, 10000],
        'p_qty@000003' => [3, 20001, 20003, 3]], 'physical results');
    check(!$db->table('qty')->exists() && Ledger::tableName('x') === 'qty@000003 as x', 'template/last table');
    check(Ledger::query()->count() === 3 && Ledger::on('tenant', 'x', 5)->count() === 10000, 'default/explicit');
    check(Ledger::query()->where('log_id', '>', 0)->count() === 3, 'ordinary range');
    check(Ledger::query()->where('log_id', 1)->value('note') === 'first', 'plain key');
    check(Ledger::query()->findOrFail('10000')->getTable('') === 'qty@000001', 'findOrFail');
    check(Ledger::withTable('000002')->find(1) === null, 'explicit pin');
    check(Ledger::findById(975310000) === null && Ledger::updateById(975310000, ['n' => 1]) === 0
        && Ledger::deleteById(975310000) === 0 && count(physical('qty')) === 3, 'missing table');
    $db->beginTransaction();
    Ledger::updateById(20002, ['n' => 20001]);
    check(Ledger::query()->withCount('children')->find(20001)?->children_count === 1, 'self withCount');
    check(Ledger::query()->whereHas('children')->pluck('log_id')->all() === [20001]
        && Ledger::query()->whereDoesntHave('children')->count() === 2, 'self whereHas');
    $db->rollBack();
    $ids = [1, 10001, 20001, 10001, 975310000];
    $q = Ledger::query('x')->whereKey($ids);
    rejected(fn () => (clone $q)->sharedLock()->get());
    rejected(fn () => (clone $q)->lockForUpdate()->first());
    check($q->count() === 3 && $q->exists() && $q->sum('n') == 0, 'aggregate');
    check((clone $q)->orderBy('x.log_id')->pluck('log_id')->all() === [1, 10001, 20001], 'pluck');
    check((clone $q)->orderByDesc('x.log_id')->pager(['x.*'], 2, 2)['list'][0]['log_id'] === 1, 'pager');
    $models = Ledger::query()->findMany($ids);
    check($models->fresh()->filter()->count() === 3, 'fresh collection');
    check(count($models) === 3 && count(iterator_to_array($q->cursor())) === 3, 'multi find/cursor');
    check($q->increment('n', 2) === 3 && $q->decrement('n') === 3 && $q->sum('n') == 3, 'arithmetic');
    check((clone $q)->where('x.note', 'first')->update(['n' => 9]) === 1, 'filtered update');
    check(Ledger::updateById(10001, ['n' => 7]) === 1 && $stale->refresh()->n === 7, 'refresh');
    check(Ledger::findById(1, ['note'], 'writer')?->note === 'first', 'writer-only connection');
    check(Ledger::query()->where(['log_id' => 1])->where('n', 9)->count() === 1, 'nested condition');
    check(Ledger::query()->where(fn ($q) => $q->whereKey([1, 10001]))->get()->count() === 2, 'nested keys');
    check($stale->newQuery()->find(1)?->note === 'first', 'hydrated newQuery');
    check(Ledger::query()->whereNone(['log_id'], '=', 1)->count() === 3, 'negative condition');
    $db->beginTransaction();
    $raw = Ledger::query('x')->whereKey([1, 10001])->whereRaw('p_x.n = ? OR p_x.n = ?', [7, 0]);
    check($raw->count() === 1 && $raw->delete() === 1 && Ledger::findById(5)?->n === 0, 'raw OR exceeded requested IDs');
    $db->rollBack();
    $old = Ledger::query('q')->find(1);
    check($old->newQuery()->where('q.log_id', 1)->first()?->note === 'first', 'numeric model alias');
    $old->n = 10;
    check($old->save() && Ledger::findById(1)?->n === 10, 'historical model save');
    $old->log_id = 10002;
    rejected(fn () => $old->save());
    $dirty = TrashedLedger::findById(1);
    $dirty->log_id = 10001;
    rejected(fn () => $dirty->delete());
    $dirty->log_id = 2;
    rejected(fn () => $dirty->forceDelete());
    check(TrashedLedger::findById(10001) !== null && Ledger::findById(2) !== null, 'changed primary key targeted another row');
    try {
        Ledger::query()->whereKey([1, 10001])->update(['note' => 'b1']);
        throw new RuntimeException('Expected second-table constraint violation');
    } catch (QueryException $e) {
        check(($e->getPrevious()->errorInfo[1] ?? 0) === 1062 && Ledger::findById(1)->note === 'first', 'partial update');
    }
    rejected(fn () => $q->increment('x.log_id'));
    rejected(fn () => Ledger::withTable('000001')->create(['note' => 'old']));
    rejected(fn () => Ledger::query()->upsert([['note' => 'new']], ['note']));
    rejected(fn () => Ledger::query()->firstOrCreate(['note' => 'first']));
    ReferenceRow::query()->insert([['n' => 1], ['n' => 10001]]);
    check(ReferenceRow::with('entry')->get()->pluck('entry.note')->all() === ['first', 'done'], 'eager loading');
    check(Ledger::query('l')->join('qty_ref as r', 'r.n', '=', 'l.log_id')->whereKey($ids)
        ->orderBy('l.log_id')->pluck('l.note')->all() === ['first', 'done'], 'join with alias');
    checkWriteLimits($db);
    check(TrashedLedger::query('x')->whereKey($ids)->delete() === 3 && TrashedLedger::query()->findMany($ids)->isEmpty(), 'soft delete');
    check(TrashedLedger::query()->onlyTrashed()->whereKey($ids)->restore() === 3, 'restore');
    check(TrashedLedger::query()->whereKey([4, 10004])->forceDelete() === 2, 'force delete');
    check(Ledger::query('s')->whereKey([2, 10002])->delete() === 2, 'alias delete');
    check(Ledger::destroy([3, 10003]) === 2 && Ledger::deleteById(10000) === 1, 'destroy and byId');
    check(Ledger::findById(3) === null && Ledger::findById(10003) === null && Ledger::findById(10004) === null, 'physical deletes');
    check(Ledger::query()->where('n', 0)->update(['n' => 5]) === 2 && Ledger::findById(5)->n === 0, 'ordinary write leaked');
    echo "numeric: 20003 rows, lifecycle, routing, pagination, eager loading, soft and hard deletes OK\n";
    echo "numeric: self withCount and whereHas, scoped and raw conditions, changed key, shared locks, join, atomic multi-table update OK\n";
    $config->set('databases.peer', $config->get('databases.tenant'));
    checkRouting($db);
    checkTransactions($db, Db::connection('peer'));

    $db->statement('CREATE TABLE `p_old_qty@00001` LIKE p_old_qty');
    $db->table('old_qty@00001')->insert(['log_id' => 3000000, 'note' => 'legacy']);
    checkRollover();
    $db->statement('CREATE TABLE `p_bad_qty@000002` LIKE p_bad_qty');
    rejected(fn () => BrokenLedger::query()->insertGetId(['note' => 'gap']));
    $db->statement('CREATE TABLE `p_bad_qty@000001` LIKE p_bad_qty');
    $db->table('bad_qty@000001')->insert(['log_id' => 10001, 'note' => 'misplaced']);
    rejected(fn () => BrokenLedger::query()->count());
    $db->statement('CREATE TABLE `p_bad_qty@00001` LIKE p_bad_qty');
    rejected(fn () => BrokenLedger::query()->count());
    $db->statement('SET SESSION auto_increment_increment = 2');
    rejected(fn () => Work::query()->insert(['note' => 'step']));
    $db->statement('SET SESSION auto_increment_increment = 1');
    $db->beginTransaction();
    Work::query()->insert(rows(4, 'work-'));
    check(Work::findById(4)?->note === 'work-4', 'read own write');
    try {
        Work::query()->insert([['note' => 'five'], ['note' => 'dup'], ['note' => 'dup']]);
        throw new RuntimeException('Expected 1062');
    } catch (QueryException $e) {
        check(($e->getPrevious()->errorInfo[1] ?? 0) === 1062, $e->getMessage());
    }
    check($db->transactionLevel() === 1 && $db->getPdo()->inTransaction(), 'lost outer transaction');
    $db->commit();
    check(Work::withTable('000001')->count() === 4 && Work::query()->count() === 0, 'partial batch after rollback');
    $db->beginTransaction();
    ResetLedger::query()->insert(rows(6, 'rollback-'));
    $db->rollBack();
    check(count(physical('reset_qty')) === 2 && !ResetLedger::query()->exists(), 'rollback DDL');
    foreach ([ReadFirstLedger::class, LockFirstLedger::class] as $class) {
        $class::query()->insert(rows(5, 'full-'));
        $class::query()->prepareForInsert();
        check($class::query()->count() === 0, 'prebuilt tail should be empty');
    }
    check(TxLedger::query()->prepareForInsert() === 'tx_qty@000001', 'first table preparation');
    TxLedger::query()->insert(rows(4, 'tx-'));
    check(TxLedger::query()->prepareForInsert() === 'tx_qty@000001' && count(physical('tx_qty')) === 1, 'early rollover');
    TxLedger::query()->insert(['note' => 'tail']);
    $db->beginTransaction();
    check(TxLedger::query()->where('note', 'tail')->lockForUpdate()->first()?->log_id === 5, 'tail lock');
    check(TxLedger::on('peer')->prepareForInsert() === 'tx_qty@000002', 'adjacent table preparation under lock');
    $db->rollBack();
    $db->transaction(function () use ($db) {
        $db->table('qty_ref')->count();
        $id = TxLedger::query()->insertGetId(['note' => 'prepared']);
        check($id === 6 && TxLedger::findById(6)->note === 'prepared' && TxLedger::updateById(6, ['n' => 1]) === 1, 'prepared RR');
    });
    LiveLedger::query()->insert(rows(4, 'live-'));
    WarmLedger::query()->insert(rows(4, 'old-'));
    RaceLedger::query()->insert(rows(4, 'prior-'));
    RaceBatch::query()->insert(rows(2, 'prior-'));
    echo "numeric: five-digit 3000000, invalid old groups, duplicate and outer rollback OK\n";
});
