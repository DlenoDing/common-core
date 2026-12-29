<?php

declare(strict_types=1);

use Dleno\CommonCore\Model\BaseModel;
use Hyperf\Database\Model\SoftDeletes;
use Hyperf\DbConnection\Db;

require __DIR__ . '/bootstrap.php';

class Monthly extends BaseModel
{
    protected ?string $table = 'task_log';
    protected string $primaryKey = 'log_id';
    protected $splitMode = self::SPLIT_MODE_MONTH;
    protected array $guarded = [];
}
class Notes extends Monthly
{
    protected ?string $table = 'notes';
    protected $splitMode = self::SPLIT_MODE_NO;
}
class SoftNotes extends Notes { use SoftDeletes; }
class SoftMonthly extends Monthly { use SoftDeletes; }
class FirstMonth extends Monthly { protected ?string $table = 'first_month'; }
class EmptyMonth extends Monthly { protected ?string $table = 'empty_month'; }
class Numbered extends Monthly
{
    protected ?string $table = 'numbered';
    protected ?string $connection = 'tenant';
    protected $splitMode = self::SPLIT_MODE_NUM;
    protected $splitMaxNum = 1000;
}
class ConcurrentMonth extends Monthly { protected ?string $table = 'race'; }
class ManualList extends Numbered { protected ?string $table = 'manual_list'; }
class PrepareMonth extends Monthly
{
    protected ?string $table = 'prepare_log';
    protected ?string $connection = null; // 关联时继承父模型的连接
}
class UnionNotes extends Notes
{
    protected ?string $table = 'union_notes';
    protected ?string $connection = 'tenant';
    public function months() { return $this->hasMany(PrepareMonth::class, 'hits', 'log_id'); }
}
class PageLedger extends Monthly
{
    protected ?string $table = 'page_ledger';
    protected $splitMode = self::SPLIT_MODE_NUM_AUTO;
    protected $splitMaxNum = 2;
}

function checkPrepareFailure($db, $config): void
{
    $month = date('Y-m', strtotime('first day of next month')); // 不能与当前分表重合
    // 默认库没有模板表。不带后缀的构造只记日志，跨连接关联仍可建立。
    $config->set('databases.default', ['prefix' => 'none_'] + $config->get('databases.tenant'));
    new PrepareMonth();
    $known = new ReflectionProperty(BaseModel::class, 'hasTable');
    $forget = fn () => $known->setValue(null, []);
    $lockFails = static function ($sql) {
        if (str_contains($sql, 'GET_LOCK(')) {
            throw new RuntimeException('lock unavailable');
        }
    };
    Hyperf\Database\Connection::beforeExecuting($lockFails);
    try {
        PrepareMonth::withTable($month, 'tenant');
        throw new LogicException('prepare failure was hidden');
    } catch (RuntimeException $e) {
        check($e->getMessage() === 'lock unavailable', 'original prepare error');
    } finally {
        Hyperf\Database\Connection::clearBeforeExecutingCallbacks();
    }
    check(PrepareMonth::withTable($month, 'tenant')->insertGetId(['note' => 'ready']) === 1, 'prepare again');

    // 写库连不上时，仍可从读库读取已有分表。
    $config->set('databases.no_writer', [
        'read' => ['host' => 'mysql'], 'write' => ['host' => '127.0.0.1', 'port' => 1],
    ] + $config->get('databases.tenant'));
    $forget();
    check(PrepareMonth::withTable($month, 'no_writer')->get()->pluck('note')->all() === ['ready'], 'read without writer');

    // 模型未指定连接时使用默认库及其表前缀。
    $db->statement("CREATE TABLE `none_prepare_log@$month` LIKE p_prepare_log");
    $forget();
    check(PrepareMonth::withTable($month)->count() === 0, 'default connection prefix');

    PrepareMonth::on('tenant')->insert(['note' => 'child', 'hits' => 1]);
    $parent = UnionNotes::query()->find(1);
    Hyperf\Database\Connection::beforeExecuting($lockFails);
    $db->beginTransaction();
    try {
        // 事务内首次访问已有分表会直接取锁。取锁失败不影响已有表的读写。
        $forget();
        check(PrepareMonth::on('tenant')->get()->count() === 1, 'hydrate in transaction');
        $forget();
        check(PrepareMonth::on('tenant')->create(['note' => 'new'])->exists, 'create in transaction');
        $forget();
        check($parent->months()->get()->pluck('note')->all() === ['child'], 'relation in transaction');
        $forget();
        check(PrepareMonth::withTable($month, 'tenant')->value('note') === 'ready', 'existing shard in transaction');
    } finally {
        $db->rollBack();
        Hyperf\Database\Connection::clearBeforeExecutingCallbacks();
    }
    echo "prepare failure surfaced before transactions, existing shards unaffected OK\n";
}

function checkUnionCounts($db): void
{
    $ids = fn () => UnionNotes::query()->select('log_id');
    $first = fn () => $ids()->groupBy('log_id')->orderBy('log_id')->limit(1);
    $cases = [
        'branch limit' => [$first()->unionAll($ids()->where('log_id', 4)), 2],
        'distinct' => [$first()->union($ids()->where('log_id', 1)), 1],
        'all' => [$first()->unionAll($ids()->where('log_id', 1)), 2],
        'outer page' => [$ids()->groupBy('log_id')->unionAll($ids())->orderBy('log_id')->offset(6)->limit(1), 8],
        'branch order binding' => [$ids()->groupBy('log_id')->orderByRaw('log_id = ? DESC', [3])->limit(1)->unionAll($ids()), 5],
        'union order binding' => [$ids()->groupBy('log_id')->unionAll($ids())->orderByRaw('log_id = ? DESC', [3]), 8],
    ];
    foreach ($cases as $name => [$query, $total]) {
        check((clone $query)->groupCount() === $total, "$name groupCount");
        foreach ([1, 2] as $number) {
            $rows = min(5, max(0, $total - 5 * ($number - 1)));
            $page = (clone $query)->pager(['*'], 5, $number);
            check($page['pager']['itemTotal'] === $total && count($page['list']) === $rows, "$name pager");
            $page = (clone $query)->paginate(5, ['*'], 'page', $number);
            check($page->total() === $total && count($page->items()) === $rows, "$name paginate");
        }
    }
    $columns = [
        [UnionNotes::query()->join('notes as n', 'n.hits', '=', 'union_notes.hits', 'left')->groupBy('union_notes.log_id')
            ->unionAll(UnionNotes::query()->select('union_notes.*')), ['union_notes.*'], 8],
        [UnionNotes::query()->unionAll($ids()), ['log_id'], 8],
    ];
    foreach ($columns as [$query, $select, $total]) {
        $base = (clone $query)->toBase()->paginate(5, $select, 'page', 2);
        check($base->total() === $total && count($base->items()) === 3
            && (clone $query)->paginate(5, $select, 'page', 1)->total() === $total
            && $query->pager($select, 5, 1)['pager']['itemTotal'] === $total, 'page columns');
    }
    $both = UnionNotes::query()->unionAll(UnionNotes::query())->toBase();
    check($both->getCountForPagination(['log_id']) === 8 && $both->getCountForPagination() === 8, 'count column');
    // 首分支按 ID 找不到分表时，其余分支仍要计入。
    $missing = EmptyMonth::query(null, 'tenant', 975310000)->select('log_id')->unionAll($ids());
    check((clone $missing)->groupCount() === 4 && (clone $missing)->pager(['*'], 5, 1)['pager']['itemTotal'] === 4
        && $missing->paginate(5, ['*'], 'page', 1)->total() === 4, 'missing first shard');
    echo "UNION totals for groupCount, pager and paginate OK\n";
}

function checkManualList($db): void
{
    // 兼容只保留业务后缀表的旧库。先指定表，再构造空模型取事务连接。
    $db->statement('CREATE TABLE `p_manual_list@139` LIKE p_notes');
    ManualList::withTable('139')->insert(['note' => 'old']);
    $sql = [];
    Hyperf\Database\Connection::beforeExecuting(static function ($query) use (&$sql) {
        $sql[] = $query;
    });
    try {
        $delete = ManualList::withTable('139');
        $insert = ManualList::withTable('139');
        Db::connection((new ManualList())->getConnectionName())->transaction(function () use ($delete, $insert) {
            $delete->where('note', 'old')->delete();
            $insert->insert(['note' => 'new']);
        });
        check(count($sql) === 2 && ManualList::withTable('139')->value('note') === 'new', 'manual replace SQL');
        $sql = [];
        $model = new ManualList();
        check($model->getTable() === 'manual_list@00001' && $model->getTable('x') === 'manual_list@00001 as x'
            && count($sql) === 1, 'missing template: one lookup, no DDL');
        try {
            $model->newQuery()->count();
            throw new RuntimeException('missing physical table should fail');
        } catch (Hyperf\Database\Exception\QueryException $e) {
            check($e->errorInfo[1] === 1146, 'missing physical table');
        }

        $pending = new ManualList(['note' => 'rollback']);
        $db->statement('CREATE TABLE p_manual_list LIKE p_notes');
        check(!(new ManualList())->splitSetTableByPrimaryId(1)->newQuery()->exists(), 'first use by ID creates target');
        $sql = [];
        check((new ManualList())->setTable('manual_list')->getTable() === 'manual_list', 'explicit base table');
        check((new ManualList())->splitSetTableByPrimaryId(1)->getTable() === 'manual_list@00001'
            && (new ManualList(['log_id' => 1]))->getTable() === 'manual_list@00001' && !$sql, 'warm by ID without lookup');
        $db->statement('ALTER TABLE p_manual_list AUTO_INCREMENT=1001');
        $db->beginTransaction();
        check($pending->save() && $pending->getKey() === 1001 && $db->getPdo()->inTransaction(), 'first use in transaction');
        $db->rollBack();
        check(!ManualList::withTable('00002')->exists(), 'manual first save rollback');
        $db->statement('ALTER TABLE p_manual_list AUTO_INCREMENT=2001');
        check($pending->getTable() === 'manual_list@00002' && ManualList::tableName() === 'manual_list@00003', 'per-instance routing');
        check((new ManualList())->qualifyColumn('note') === 'manual_list@00003.note', 'manual qualified column');
        check((new ManualList())->newInstance()->getTable() === 'manual_list@00003', 'manual new instance');
        check(unserialize(serialize(new ManualList()))->getTable() === 'manual_list@00003', 'serialized before first use');
        ManualList::withTable('00003')->insert([['note' => 'a'], ['note' => 'b']]);
        $sql = [];
        check(ManualList::query()->get()->count() === 2 && count($sql) === 2, 'one lookup per query, none per row');
    } finally {
        Hyperf\Database\Connection::clearBeforeExecutingCallbacks();
    }
    echo "manual suffixes without template, lazy routing, rollback and SQL counts OK\n";
}

function checkFailedDateLookup($db, int $duplicate): void
{
    $old = '2020-02';
    $tables = ['task_log@2020-01', "task_log@$old", 'task_log@' . date('Y-m')];
    foreach ($tables as $table) {
        $db->statement("ALTER TABLE `p_$table` ADD deleted_time DATETIME NULL");
    }
    $snapshot = fn () => array_map(fn ($table) => $db->table($table)->orderBy('log_id')->get()->toArray(), $tables);
    $before = $snapshot();
    $db->beginTransaction();
    $db->table('notes')->insert(['hits' => 0]);
    $joined = fn ($q) => $q->join('notes as n', 'n.hits', '=', 'm.hits')->limit(1);
    check($joined(Monthly::withTable($old, 'tenant', 'm'))->exists(), 'joined lookup control');
    $model = new Monthly([], 'tenant', $old);
    foreach ([999999, $duplicate, 0] as $id) {
        $on = Monthly::on('tenant', 'm', $id)->where('m.log_id', -1)->orWhere('m.hits', 0);
        $raw = Monthly::query(null, 'tenant', $id)->whereRaw('log_id = ? OR hits = ?', [-1, 0]);
        $manual = $model->splitSetTableByPrimaryId($id)->newQuery();
        check(!$db->table('notes')->addWhereExistsQuery($manual->toBase())->exists(), 'empty EXISTS subquery');
        check(!$db->table('notes')->whereIn('hits', (clone $raw)->select('hits'))->exists(), 'empty OR subquery');
        foreach ([$on, $raw, $manual] as $q) {
            check((clone $q)->first() === null && !$q->exists() && $q->get()->isEmpty() && $q->count() === 0,
                "failed date lookup read $id");
            check($q->update(['note' => 'wrong']) === 0 && $q->increment('hits') === 0 && $q->delete() === 0,
                "failed date lookup write $id");
        }
        $soft = SoftMonthly::on('tenant', 'm', $id)->whereRaw('log_id = ? OR hits = ?', [-1, 0]);
        check($soft->delete() === 0 && $soft->withoutGlobalScopes()->forceDelete() === 0, 'soft and force delete');
        check($joined($on)->delete() === 0, 'joined delete');
        check($raw->groupBy('log_id')->pager(['log_id'], 10, 1)['pager']['itemTotal'] === 0, 'empty page');
        check($snapshot() == $before, 'failed date lookup changed data');
        check($model->splitSetTableByPrimaryId(500)->newQuery()->whereKey(500)->value('note') === 'seed' && !$manual->exists(),
            'new route must not change an existing query');
    }
    foreach ([new Monthly(['log_id' => 90001], 'tenant'), $model->splitSetTableByPrimaryId(90002)] as $row) {
        $row->note = 'inserted';
        check($row->save(), 'insert after missing ID');
        $row->note = 'changed';
        check($row->save() && Monthly::findById($row->getKey(), ['*'], 'tenant')?->note === 'changed', 'save after insert');
    }
    $db->rollBack();
    check($snapshot() == $before, 'date lookup rollback');
    echo "missing, duplicate and zero date IDs, OR, direct switching and save OK\n";
}

function checkWriteGuards($base): void
{
    $rows = (clone $base)->whereIn('log_id', [701, 702]);
    // 第二个分支故意不带绑定，避免参数数量错误掩盖只写首个分支的问题。
    $union = (clone $rows)->unionAll((clone $base)->whereNull('log_id'))->limit(0);
    check((clone $union)->get()->isEmpty(), 'read UNION LIMIT 0');
    $page = (clone $rows)->orderBy('log_id')->offset(1)->limit(1);
    $scoped = (clone $rows)->withGlobalScope('page', fn ($q) => $q->offset(1)->limit(1));
    $writes = [
        'update' => [['note' => 'wrong']], 'increment' => ['hits'], 'decrement' => ['hits'], 'touch' => ['note'],
        'incrementEach' => [['hits' => 1]], 'decrementEach' => [['hits' => 1]],
    ];
    $having = (clone $rows)->groupBy('log_id')->havingRaw('MAX(log_id) = 702');
    foreach ([$scoped, $union, $page, $having] as $query) {
        foreach ($writes as $method => $args) {
            rejected(fn () => (clone $query)->$method(...$args));
        }
    }
    // forceDelete 跳过作用域，硬删支持 HAVING。
    rejected(fn () => $scoped->delete());
    foreach ([$union, $page] as $query) {
        rejected(fn () => (clone $query)->delete());
        rejected(fn () => (clone $query)->forceDelete());
    }
    $only = (clone $rows)->withGlobalScope('only702', fn ($q) => $q->whereKey(702));
    check($only->incrementEach(['hits' => 1]) === $only && (clone $rows)->orderBy('log_id')->pluck('hits')->all() === [0, 1]
        && $only->decrementEach(['hits' => 1]) === $only, 'scoped batch increment and decrement');
    $only->macro('incrementEach', fn ($q, $columns) => $columns);
    check($only->incrementEach(['hits' => 2]) === ['hits' => 2], 'batch macro priority');
    check((clone $rows)->groupBy('log_id')->orderByDesc('log_id')->limit(1)->increment('hits') === 1
        && (clone $rows)->where('hits', 1)->value('log_id') === 702
        && (clone $rows)->whereKey(702)->decrement('hits') === 1, 'limited increment and decrement');
    check($rows->whereNull('note')->count() === 2, 'unexpected model write');
}

function checkSoftDeletes($db): void
{
    $db->statement('ALTER TABLE p_notes ADD deleted_time DATETIME NULL');
    $db->beginTransaction();
    $db->table('notes')->insert([['log_id' => 701], ['log_id' => 702]]);
    checkWriteGuards(SoftNotes::on('tenant'));
    $base = SoftNotes::on('tenant', 'e');
    $both = (clone $base)->whereKey([701, 702]);
    rejected(fn () => (clone $both)->having('e.log_id', '=', 702)->delete());
    $query = (clone $base)->where('log_id', 701);
    check($query->first() && $query->delete() === 1 && !$query->exists(), 'soft delete after first');
    check($both->decrementEach(['hits' => 1]) === $both
        && $both->withTrashed()->orderBy('log_id')->pluck('hits')->all() === [0, -1], 'batch write changed trashed row');
    rejected(fn () => (clone $base)->onlyTrashed()->having('e.log_id', '=', 702)->restore());
    check((clone $base)->onlyTrashed()->whereKey(701)->restore() === 1, 'alias restore');
    check((clone $base)->withoutTrashed()->whereKey(701)->delete() === 1, 'withoutTrashed');
    check((clone $base)->withTrashed()->where('e.log_id', 702)->delete() === 1, 'withTrashed');
    check((clone $base)->onlyTrashed()->whereKey(702)->restore() === 1
        && (clone $base)->withTrashed()->where('notes.log_id', 702)->delete() === 1, 'legacy soft delete');
    $trash = (clone $base)->onlyTrashed()->whereKey([701, 702]);
    check($trash->count() === 2 && $trash->cursor()->current()->forceDelete() && $trash->count() === 1,
        'soft delete must keep both rows until forceDelete');
    $base->onDelete(fn ($q) => $q->getQuery()->from);
    check($base->delete() === 'notes', 'custom delete callback table');
    $db->rollBack();
}

function checkJoinedDeletes($db): void
{
    $db->statement('CREATE TABLE p_refs (seq INT PRIMARY KEY, target INT) ENGINE=InnoDB');
    $db->statement('INSERT INTO p_refs VALUES (1,701),(2,702),(3,702)');
    $rows = [['log_id' => 701], ['log_id' => 702]];
    foreach ([Notes::class => null, Monthly::class => '2010-12', Numbered::class => '00001'] as $model => $suffix) {
        $base = $model::withTable($suffix, 'tenant');
        $table = $base->getQuery()->from;
        $db->beginTransaction();
        $db->table($table)->insert($rows);
        checkWriteGuards($base);
        $alias = $model::withTable($suffix, 'tenant', 'e');
        $cursor = (clone $alias)->whereKey(702)->cursor()->current();
        check($cursor->refresh()->getTable('') === $table && $cursor->newQuery()->find(702)?->getKey() === 702,
            "$table cursor alias");
        $legacy = (clone $alias)->join('refs as r', 'r.target', '=', "$table.log_id");
        check((clone $legacy)->orderByDesc('r.seq')->limit(1)->delete() === 1 && $legacy->delete() === 1,
            "$table joined by original name");
        $db->table($table)->insert($rows);
        check((clone $alias)->whereKey([701, 702])->orderByDesc('e.log_id')->limit(1)->delete() === 1
            && (clone $alias)->whereKey(701)->forceDelete() === 1, "$table qualified delete and forceDelete");
        $db->table($table)->insert($rows);
        $bare = (clone $alias)->where('log_id', 702)->offset(0)->limit(1);
        check($bare->delete() === 1 && !$bare->whereKey(702)->exists(), "$table reuse after delete");
        $db->table($table)->insert($rows[1]);
        check((clone $base)->whereIn('log_id', [701, 702])->orderByDesc('log_id')->limit(1)->delete() === 1,
            "$table single table limit");
        $db->table($table)->insert($rows[1]);
        $joined = (clone $base)->join('refs as r', 'r.target', '=', "$table.log_id");
        rejected(fn () => (clone $joined)->offset(1)->limit(1)->delete());
        rejected(fn () => (clone $joined)->unionAll(clone $base)->limit(1)->delete());
        check((clone $joined)->limit(0)->delete() === 0, "$table joined LIMIT 0");
        $q = $model::withTable($suffix, 'tenant', 'e')->join('refs as r', 'r.target', '=', 'e.log_id')
            ->orderByRaw('p_r.seq + ? DESC', [1])->limit(1);
        $sql = $q->toSql();
        check($q->delete() === 1 && $q->value('e.log_id') === 701, "$table ordered alias delete");
        check($q->toSql() === $sql && $q->getBindings() === [1], "$table changed query");
        check((clone $q)->from("$table AS e")->forceDelete() === 1 && $q->delete() === 0, "$table repeated delete");
        check($db->table('refs')->count() === 3, "$table deleted joined rows");

        $db->table($table)->insert($rows);
        $group = (clone $joined)->selectRaw('COUNT(*) AS total')->groupBy("$table.log_id")->having('total', '>', 1);
        check($group->delete() === 1 && (clone $joined)->value('r.target') === 701, "$table ignored HAVING");
        check((clone $base)->whereIn('log_id', [701, 702])->groupBy('log_id')
            ->havingRaw('MAX(log_id) > ?', [701])->delete() === 0, "$table single table HAVING");
        $db->table($table)->insert($rows[1]);
        $scoped = (clone $base)->withGlobalScope('linked', fn ($q) => $q
            ->join('refs as r', 'r.target', '=', "$table.log_id")->orderByDesc('r.seq')->offset(0)->limit(1));
        check($scoped->delete() === 1 && $joined->value('r.target') === 701, "$table scoped join");
        $db->rollBack();
    }
    echo "plain, monthly and manual joined deletes OK\n";
}

function checkReadWritePagination($db, $config): void
{
    // 两个独立库模拟读库尚未建表、只有空表、只同步了一条记录。
    $db->statement('CREATE DATABASE replica');
    $db->statement('CREATE TABLE p_page_ledger LIKE p_notes');
    PageLedger::on('tenant')->insert([['note' => 'a'], ['note' => 'b'], ['note' => 'c']]);
    Numbered::withTable('00002', 'tenant')->insert([['note' => 'b'], ['note' => 'c']]);
    $config->set('databases.split', [
        'read' => ['host' => 'mysql', 'database' => 'replica'],
        'write' => ['host' => 'mysql', 'database' => 'test'], 'sticky' => false,
    ] + $config->get('databases.tenant'));
    $all = PageLedger::on('split')->whereKey([1, 2, 3]);
    $group = (clone $all)->select('log_id')->groupBy('log_id')->orderBy('log_id');
    check($group->groupCount() === 3 && PageLedger::on('split')->groupBy('log_id')->groupCount() === 1, 'reader missing shards');
    $tables = ['page_ledger@000001', 'task_log@2020-02', 'numbered@00002', 'notes'];
    foreach ([...$tables, 'page_ledger@000002'] as $table) {
        $db->statement("CREATE TABLE replica.`p_$table` LIKE test.`p_$table`");
    }
    $page = (clone $group)->paginate(10, ['*'], 'page', 1);
    check($page->total() === 3 && count($page->items()) === 3, 'empty replica paginate');
    check($all->having('log_id', '>', 0)->pager(['*'], 10, 1)['pager']['itemTotal'] === 3, 'HAVING read replica');
    check(Notes::onWriteConnection('split')->groupBy('log_id')->groupCount() === 3, 'empty replica group count');
    foreach ($tables as $table) {
        $db->statement("INSERT INTO replica.`p_$table` SELECT * FROM test.`p_$table` LIMIT 1");
    }
    $month = Monthly::on('split', null, 500)->select('log_id')->groupBy('log_id')->orderBy('log_id');
    $count = $db->table('notes')->selectRaw('COUNT(*)')->where('note', 'a');
    $union = Notes::on('split')->select('log_id')->groupBy('log_id')->unionAll(Notes::on('split')->select('log_id'));
    foreach ([2, 6] as $total) {
        $page = (clone $union)->pager(['*'], 10, 1);
        check($page['pager']['itemTotal'] === $total && count($page['list']) === $total, 'UNION pager routing');
        $page = (clone $union)->paginate(10, ['*'], 'page', 1);
        check($page->total() === $total && count($page->items()) === $total
            && (clone $union)->groupCount() === $total, 'UNION count routing');
        $union->useWritePdo();
    }
    $sort = Notes::on('split')->selectRaw('MAX(log_id)')->toBase();
    foreach ([[$group, [1, 2, 3]], [$month, [500, 501, 502]]] as [$query, $ids]) {
        $rows = (clone $query)->addSelect(['total' => $count])->orderBy($sort)->get();
        check($rows->pluck('total')->all() === [2, 2, 2], 'query builder subqueries');
        $page = $query->pager(['*'], 10, 1);
        check($page['pager']['itemTotal'] === 3 && array_column($page['list'], 'log_id') === $ids, 'partial replica pager');
    }
    foreach ([Notes::on('split'), Monthly::withTable('2020-02', 'split'), Numbered::withTable('00002', 'split')] as $query) {
        $query->select('log_id')->groupBy('log_id');
        $page = (clone $query)->pager(['*'], 10, 1);
        check($page['pager']['itemTotal'] === 1 && count($page['list']) === 1, 'ordinary query bypassed reader');
        $query->useWritePdo();
        $page = (clone $query)->pager(['*'], 10, 1);
        check($page['pager']['itemTotal'] === 3 && count($page['list']) === 3, 'writer pager');
        $page = $query->paginate(10, ['*'], 'page', 1);
        check($page->total() === 3 && count($page->items()) === 3, 'writer paginate');
    }
    echo "write and read routing for groupCount, pager, paginate and HAVING OK\n";
}

Swoole\Coroutine\run(function () use ($argv, $config) {
    $db = Db::connection('tenant');
    if ($argv[1] === 'race') {
        $work = [];
        for ($i = 0; $i < 10; ++$i) {
            $suffix = '2038-0' . ($i % 3 + 1);
            $work[] = fn () => ConcurrentMonth::withTable($suffix, 'tenant')->insertGetId(['note' => 'race']);
        }
        check(count(Hyperf\Coroutine\parallel($work)) === 10, 'concurrent writers');
        return;
    }
    if ($argv[1] === 'verify') {
        $ids = [];
        foreach (['2038-01', '2038-02', '2038-03'] as $month) {
            array_push($ids, ...ConcurrentMonth::withTable($month, 'tenant')->pluck('log_id')->all());
        }
        check(count($ids) === 30 && count(array_unique($ids)) === 30, '3 processes × 10 writes');
        echo "30 unique IDs across three shards\n";
        return;
    }

    $version = $db->getPdo()->query('SELECT VERSION()')->fetchColumn();
    echo "MySQL $version\n";
    foreach (['notes', 'task_log', 'taskXlog@2020-01', 'first_month', 'empty_month', 'numbered', 'race', 'prepare_log', 'union_notes'] as $name) {
        $db->statement("CREATE TABLE `p_$name` (log_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, note VARCHAR(50), hits INT DEFAULT 0) ENGINE=InnoDB");
    }
    // 连续预建，不先查询或写入首张空表。MySQL 8 可能还没有初始化它的自增计数。
    $months = array_map(fn ($m) => EmptyMonth::withTable($m, 'tenant'), ['2030-01', '2030-02', '2030-03']);
    check(array_map(fn ($q) => $q->insertGetId(['note' => 'first']), $months) === [1, 10001, 20001], 'empty month ID reserve');
    check(Numbered::tableName() === 'numbered@00001', 'initial numeric shard');
    $db->statement('ALTER TABLE p_numbered AUTO_INCREMENT=1001');
    foreach ([FirstMonth::class, Numbered::class] as $class) {
        $db->beginTransaction();
        $db->table('notes')->insert(['note' => 'rollback']);
        check($class::on('tenant')->count() === 0 && $db->getPdo()->inTransaction(), 'cold DDL committed transaction');
        $db->rollBack();
        check(!$db->table('notes')->exists(), 'rollback failed');
    }
    check(Numbered::tableName() === 'numbered@00002', 'numeric shard after advancing base');
    check((int) Numbered::on('tenant')->insertGetId(['note' => 'num']) === 1001, 'numbered shard');
    check(Numbered::findById(1001)?->note === 'num' && Numbered::query()->value('note') === 'num', 'numeric routing');
    check(!Numbered::withTable('00001')->exists(), 'explicit numeric shard');
    echo "date and number rollback, numeric rollover OK\n";
    checkManualList($db);
    $db->table('union_notes')->insert(array_fill(0, 4, ['note' => 'u']));
    checkUnionCounts($db);
    checkPrepareFailure($db, $config);

    // ById 从写库定位和回读，读库不可达也不能改变结果。
    $config->set('databases.writer', [
        'read' => ['host' => '127.0.0.1', 'port' => 1], 'write' => ['host' => 'mysql'],
    ] + $config->get('databases.tenant'));
    $old = '2020-01';
    if ($db->selectOne("SHOW VARIABLES LIKE 'information_schema_stats_expiry'")) {
        $db->statement('SET SESSION information_schema_stats_expiry=86400');
    }
    $db->statement('CREATE TABLE `p_task_log@2020-01` LIKE p_task_log');
    $db->statement('ALTER TABLE `p_task_log@2020-01` AUTO_INCREMENT=500');
    $prior = Monthly::withTable('2020-02', 'tenant');
    check((int) $prior->insertGetId(['note' => 'seed']) === 500, 'legacy empty seed');
    $db->select("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_NAME='p_task_log@2020-02'");
    $prior->insert(['note' => 'before switch']);
    $current = Monthly::on('tenant');
    $late = $prior->insertGetId(['note' => 'late']);
    $next = $current->insertGetId(['note' => 'current']);
    check((int) $late === 502 && (int) $next === 10502, 'cached stats or late writer overlap');
    $db->table('taskXlog@2020-01')->insert(['log_id' => $late, 'note' => 'other']);
    Monthly::withTable('2010-12', 'tenant')->count();
    $record = Monthly::findById($late, ['*'], 'tenant');
    check($record?->note === 'late' && $record->getConnectionName() === 'tenant', 'prefix or wrong shard');
    $record->note = 'edited';
    check($record->save() && Monthly::withTable('2020-02', 'tenant')->where('log_id', $late)->value('note') === 'edited', 'hydrate/save');
    check(Monthly::findById($next, ['*'], 'tenant')?->note === 'current', 'empty history hid current');
    check(Monthly::query('m', 'tenant', $next)->where('m.log_id', $next)->first()?->note === 'current', 'alias');
    $aliased = Monthly::query('m', 'writer', $late)->where('m.log_id', $late)->first();
    check($aliased?->note === 'edited', 'writer routing or alias');
    $aliased->note = 'updated';
    check($aliased->save() && Monthly::findById($late, ['*'], 'writer')?->note === 'updated', 'aliased save');
    check($aliased->delete() && Monthly::findById($late, ['*'], 'writer') === null, 'aliased delete');
    $prior->insert(['log_id' => $late, 'note' => 'restored']);
    Monthly::withTable($old, 'tenant')->insert(['log_id' => $late, 'note' => 'legacy']);
    check(Monthly::findById($late, ['*'], 'tenant') === null, 'ambiguous read');
    check(Monthly::updateById($late, ['note' => 'wrong'], 'tenant') === 0 && Monthly::deleteById($late, 'tenant') === 0, 'ambiguous write');
    check(Monthly::withTable($old, 'tenant')->where('log_id', $late)->value('note') === 'legacy', 'explicit month');
    echo "seed 500, late $late, new $next, duplicate protected\n";
    checkFailedDateLookup($db, (int) $late);

    foreach (['2010-01', '2010-02', '2039-01', '2039-02'] as $suffix) {
        Monthly::withTable($suffix, 'tenant');
    }
    $ids = [];
    foreach (['2010-01', '2010-02', '2039-01', '2039-02'] as $suffix) {
        $ids[] = Monthly::withTable($suffix, 'tenant')->insertGetId(['note' => 'prebuilt']);
    }
    check(count(array_unique($ids)) === 4, 'prebuilt tables overlap');
    $db->beginTransaction();
    check(Monthly::findById(999999, ['*'], 'tenant') === null, 'missing row');
    $id = Monthly::withTable('2039-02', 'tenant')->insertGetId(['note' => 'pending']);
    check(Monthly::findById($id, ['*'], 'tenant')?->note === 'pending', 'read own write');
    check(Monthly::updateById($id, ['note' => 'update'], 'tenant') === 1, 'update');
    $db->rollBack();
    check(Monthly::findById($id, ['*'], 'tenant') === null && Monthly::deleteById($next, 'tenant') === 1, 'rollback/delete');
    $db->beginTransaction();
    $db->table('notes')->count();
    $invisible = Monthly::withTable('2040-01', 'tenant')->insertGetId(['note' => 'pending']);
    try {
        $updated = Monthly::updateById($invisible, ['note' => 'changed'], 'tenant');
        check($updated === 0, 'new shard visible to old RR snapshot');
        echo "RR snapshot before new shard, updateById rows=$updated\n";
    } catch (\Hyperf\Database\Exception\QueryException $e) {
        if (!str_starts_with($version, '5.7.') || ($e->errorInfo[1] ?? null) !== 1412) {
            throw $e;
        }
        echo "RR snapshot before new shard, MySQL 5.7 error 1412\n";
    }
    check($db->getPdo()->inTransaction(), 'old RR snapshot');
    $db->rollBack();
    $db->beginTransaction();
    $db->table('notes')->count();
    $id = Monthly::withTable('2040-01', 'tenant')->insertGetId(['note' => 'pending']);
    check(Monthly::withTable('2040-01', 'tenant')->where('log_id', $id)->update(['note' => 'changed']) === 1, 'prebuilt update');
    $db->rollBack();
    check(!Monthly::withTable('2040-01', 'tenant')->exists(), 'prebuilt rollback');
    echo "prebuild, read own write, update and rollback OK\n";

    foreach ([Monthly::class => '2020-02', Numbered::class => '00002'] as $class => $suffix) {
        $created = $class::withTable($suffix, 'tenant', 'x')->create(['note' => 'alias']);
        $id = $created->getKey();
        check($created->refresh()->note === 'alias' && $created->newQuery()->find($id)?->note === 'alias', 'alias after create');
        $query = $class::withTable($suffix, 'tenant', 'x')->where('x.log_id', $id);
        $row = $query->cursor()->current();
        check($row->newQuery()->where('x.log_id', $id)->first()?->note === 'alias', 'cursor alias');
        check($query->first()->delete() && !$query->exists(), 'delete model after alias lookup');
    }

    $db->table('notes')->insert([['note' => 'a'], ['note' => 'a'], ['note' => 'b']]);
    checkReadWritePagination($db, $config);
    $grouped = Notes::on('tenant')->groupBy('note')->having('total', '>', 1)->orderByDesc('total');
    $page = (clone $grouped)->pager(['note', $db->raw('COUNT(*) AS total')], 10, 1);
    check($page['pager']['itemTotal'] === 1 && $page['list'][0]['note'] === 'a', 'pager projection');
    $page = $grouped->selectRaw('note, SUM(log_id > ?) AS total', [0])->pager(['*'], 10, 1);
    check($page['pager']['itemTotal'] === 1 && (int) $page['list'][0]['total'] === 2, 'bound group count');
    $joined = Notes::on('tenant')->join('notes as other', 'other.log_id', '=', 'notes.log_id')
        ->select(['notes.*', 'other.*'])->groupBy('notes.log_id');
    check($joined->groupCount() === 3, 'joined group count');

    $star = Notes::on('tenant')->select('*')->selectRaw('COUNT(*) AS n')->groupBy('log_id')
        ->having('n', '>', 0)->having('note', '=', 'a');
    check($star->groupCount() === 2 && $star->pager(['*'], 1, 2)['pager']['itemTotal'] === 2, 'wildcard HAVING columns');

    $alias = Notes::on('tenant')->select('notes.*')->selectRaw('UPPER(note) AS note')
        ->groupBy('notes.log_id')->having('note', '=', 'A');
    check($alias->groupCount() === 2 && $alias->distinct()->pager(['*'], 1, 2)['pager']['itemTotal'] === 2, 'HAVING on duplicate alias');

    $mixed = Notes::on('tenant')->select('notes.*')->selectRaw('UPPER(note) AS note')
        ->groupBy('log_id')->having('note', '=', 'A')->having('log_id', '>', 0);
    check($mixed->groupCount() === 2 && $mixed->distinct()->pager(['*'], 1, 2)['pager']['itemTotal'] === 2, 'mixed HAVING');

    $distinct = Notes::on('tenant')->distinct()->groupBy('log_id');
    $page = (clone $distinct)->select('log_id', 'note')->pager(['*'], 2, 2);
    check($page['pager']['itemTotal'] === 3 && $page['pager']['pageTotal'] === 2 && count($page['list']) === 1, 'distinct page 2');
    check((clone $distinct)->pager(['note'], 2, 1)['pager']['itemTotal'] === 2, 'distinct pager columns');
    check((clone $distinct)->select('note')->groupCount() === 2 && $distinct->groupCount() === 3, 'distinct group count');
    check((clone $distinct)->select('log_id')->selectRaw('COUNT(*) AS n')->groupCount() === 3, 'distinct aggregate');
    check(Notes::on('tenant')->groupBy($db->raw('UPPER(note)'))->groupCount() === 2, 'raw group without select');
    check(Notes::on('tenant')->selectRaw('CONCAT(note, ?) AS label', ['!'])->groupBy('label')->groupCount() === 2, 'group alias');
    check(Notes::on('tenant')->select('note')->groupBy($db->raw('1'))->groupCount() === 2, 'group position');
    check(Notes::on('tenant')->select('note', 'log_id')->groupBy($db->raw('note, 2'))->groupCount() === 3, 'last group position');
    check(Notes::on('tenant')->groupBy($db->raw('IF(log_id > 0, 1, 2)'))->groupCount() === 1, 'function arguments');
    $raw = Notes::on('tenant')->selectRaw('DISTINCT CONCAT(note, ?) AS label', ['!'])->groupBy('log_id');
    check($raw->groupCount() === 2 && $raw->pager(['*'], 1, 2)['pager']['itemTotal'] === 2, 'bound raw distinct');
    $raw = Notes::on('tenant')->selectRaw('DISTINCT UPPER(note) AS x')->addSelect('log_id')->groupBy('log_id');
    check($raw->having('x', '<>', '')->groupCount() === 3, 'raw distinct with having');
    $shard = Monthly::withTable($old, 'tenant')->leftJoin('notes as u', 'u.log_id', '=', 'task_log@2020-01.log_id')
        ->select(['task_log@2020-01.*', 'u.note'])->groupBy('task_log@2020-01.log_id')->distinct();
    check($shard->groupCount() === 1, 'sharded join with duplicate columns');

    foreach ([false, true] as $deduplicate) {
        $query = Notes::on('tenant', 'o')->join('notes as u', 'u.log_id', '=', 'o.log_id')
            ->selectRaw('p_o.*, p_u.note, ? AS marker', ['ok'])->where('o.note', 'a')->groupBy('o.log_id');
        if ($deduplicate) {
            $query->distinct();
        }
        $sql = $query->toSql();
        check($query->groupCount() === 2 && $query->toSql() === $sql && $query->getBindings() === ['ok', 'a'], 'count preserves query');
        $page = $query->pager(['*'], 1, 1);
        check($page['pager']['itemTotal'] === 2 && $page['list'][0]['marker'] === 'ok', 'joined raw duplicate columns');
    }
    $joined = Notes::on('tenant', 'o')->join('notes as u', 'u.log_id', '=', 'o.log_id')
        ->selectRaw('p_u.note, p_o.*')->groupBy($db->raw('p_o.log_id'))->distinct();
    check($joined->groupCount() === 3, 'raw group with trailing wildcard');
    $page = Notes::on('tenant', 'o')->join('notes as u', 'u.log_id', '=', 'o.log_id')
        ->select(['o.log_id as id', 'o.note', 'u.note'])->groupBy('o.log_id')->distinct()->pager(['*'], 2, 2);
    check($page['pager']['itemTotal'] === 3 && count($page['list']) === 1, 'aliased group key with duplicate columns');
    $joined = Notes::on('tenant', 'o')->join('notes as u', 'u.log_id', '=', 'o.log_id')->groupBy('o.log_id')->distinct();
    check((clone $joined)->selectRaw('p_o.note, p_u.note, p_o.log_id')->groupCount() === 3, 'last raw group key');
    check((clone $joined)->selectRaw('? AS marker, p_o.*, p_u.note', ['ok'])->groupCount() === 3, 'wildcard after binding');
    check((clone $distinct)->selectRaw('GREATEST(9, log_id, 4) AS n')->groupCount() === 1, 'function argument is not a selected key');
    $other = $db->table('notes')->select('log_id as idx', 'note');
    $joined = Notes::on('tenant', 'o')->joinSub($other, 'u', 'u.idx', '=', 'o.log_id')
        ->selectRaw('p_o.*, p_u.note')->groupBy('log_id')->distinct();
    check((clone $joined)->get()->count() === 3 && $joined->groupCount() === 3, 'count after aliased list');
    $joined = Notes::on('tenant', 'o')->joinSub($other, 'u', 'u.idx', '=', 'o.log_id')->groupBy('log_id');
    $alias = (clone $joined)->select('o.*', 'u.note as note')->selectRaw('COUNT(*) AS n')->having('n', '>', 0);
    check($alias->groupCount() === 3 && $alias->distinct()->pager(['*'], 2, 2)['pager']['itemTotal'] === 3, 'wildcard and AS');
    check((clone $joined)->selectRaw('p_o.log_id, p_o.note, p_u.note')->groupCount() === 3, 'unqualified group key');
    check($joined->select(['o.log_id as id', 'o.note', 'u.note'])->distinct()->groupCount() === 3, 'unqualified aliased key');
    $self = Notes::on('tenant', 'o')->join('notes as u', 'u.log_id', '=', 'o.log_id')->groupBy('log_id');
    check((clone $self)->select(['o.*', 'u.note'])->distinct()->groupCount() === 3, 'self join keeps selected key');
    $computed = (clone $self)->select('o.*')->selectRaw('CONCAT(p_o.note, ?) AS note', ['x']);
    foreach ([(clone $computed)->havingRaw('note = ?', ['ax']), $computed->having($db->raw('note'), '=', 'ax')] as $query) {
        check((clone $query)->get()->count() === 2 && $query->groupCount() === 2, 'HAVING uses computed alias');
        check($query->distinct()->pager(['*'], 1, 2)['pager']['itemTotal'] === 2, 'distinct HAVING uses computed alias');
    }
    check($self->selectRaw('p_u.log_id, p_o.note')->groupCount() === 3, 'self join keeps other key');

    // 两侧都有 note，左侧 2 组、右侧 3 组，计数必须遵循列表中实际选择的列。
    $right = $db->table('notes')->select('log_id')->selectRaw('CONCAT(?, log_id) AS note', ['rhs-']);
    $joined = Notes::on('tenant', 'o')->joinSub($right, 'u', 'u.log_id', '=', 'o.log_id');
    foreach (['o.note' => 2, 'u.note' => 3] as $column => $total) {
        $base = (clone $joined)->groupBy('note');
        $query = (clone $base)->select($column)->selectRaw('SUM(p_o.log_id > ?) AS n', [0])->having('n', '>', 0);
        $sql = $query->toSql();
        $bindings = $query->getBindings();
        check($query->groupCount() === $total && (clone $query)->get()->count() === $total, "bare group $column");
        check($sql === $query->toSql() && $bindings === $query->getBindings(), 'group count changed the list query');
        $page = $base->pager([$column], 1, 2);
        check($page['pager']['itemTotal'] === $total && count($page['list']) === 1, "pager column $column");
    }
    // 回滚也会消耗自增 ID，按实际写入的第二条记录构造筛选值。
    $second = $db->table('notes')->where('note', 'a')->max('log_id');
    $filtered = (clone $joined)->select('o.note', 'u.note')->groupBy('o.note', 'u.note')
        ->having('o.note', '=', 'a')->having('u.note', '=', 'rhs-' . $second);
    check($filtered->groupCount() === 1 && (clone $filtered)->get()->count() === 1, 'same-name HAVING columns');
    $rhs = $db->table('notes')->select('log_id')->selectRaw("CONCAT('rhs-', log_id) AS note");
    $derived = Notes::on('tenant', 'o')->joinSub($rhs, 'u', 'u.log_id', '=', 'o.log_id')->select('o.note', 'u.note')
        ->selectRaw('SUM(p_o.log_id > ?) AS n', [0])->groupBy('o.note', 'u.note')
        ->havingRaw('n > ?', [0])->having('o.note', '=', 'a')->having('u.note', '=', 'rhs-' . $second);
    $rows = (clone $derived)->get()->count();
    check($derived->groupCount() === $rows && $derived->pager(['*'], 5, 1)['pager']['itemTotal'] === $rows, 'derived list parity');
    $aggregate = Notes::on('tenant', 'o')->joinSub($other, 'u', 'u.idx', '=', 'o.log_id')
        ->selectRaw('p_o.note, IFNULL(SUM(p_u.idx), 0) AS n, p_u.note')->groupBy('log_id');
    check($aggregate->groupCount() === 3, 'same name after aggregate');
    $stars = (clone $joined)->select('*')->selectRaw('COUNT(*) AS n')->groupBy('o.log_id')->having('n', '>', 0);
    check($stars->groupCount() === 3, 'wildcard and aggregate');
    $both = $joined->selectRaw('p_o.note, p_u.note')->groupBy('o.log_id')->distinct();
    check($both->groupCount() === 3 && $both->pager(['*'], 2, 2)['pager']['itemTotal'] === 3, 'distinct duplicate names');
    echo "group pagination, DISTINCT, HAVING, bindings and join OK\n";
    checkJoinedDeletes($db);
    checkSoftDeletes($db);
    echo "model write guards, alias reuse, cursor and soft deletes OK\n";
});
