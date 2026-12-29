<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace Dleno\CommonCore\Model;

use Dleno\CommonCore\Tools\Logger;
use Hyperf\Coroutine\Locker;
use Hyperf\Database\ConnectionInterface;
use Hyperf\Database\Exception\QueryException;
use Hyperf\Database\Model\Builder;
use Hyperf\DbConnection\Db;
use Hyperf\DbConnection\Model\Model;
use Hyperf\Stringable\Str;

use function Hyperf\Config\config;
use function Hyperf\Support\class_basename;

/**
 * Class BaseModel
 *
 * php bin/hyperf.php gen:model {table_name} --path app/Model/{Module}
 *
 * @package Dleno\CommonCore\Model
 * @mixin \Dleno\CommonCore\Model\EloquentBuilder  自定义查询构造器(pager/groupCount/insertOnDuplicate/whereFullTextDiy 等),令 IDE 可提示这些方法
 * @phpstan-consistent-constructor query()/tableName() 内 new static(...),子类须保持构造签名兼容
 */
class BaseModel extends Model
{
    protected function newBaseQueryBuilder()
    {
        return new ModelQuery($this->getConnection());
    }

    /**
     * 用项目自定义查询构造器(替代原 class_map 整类 fork)。
     * 注:Hyperf 的模型构造器工厂钩子是 newModelBuilder()(非 Laravel 的 newEloquentBuilder),
     * newModelQuery()→newModelBuilder() 全链路只认这个方法,覆盖它才能让自定义 Builder 真正生效。
     * @param \Hyperf\Database\Query\Builder $query
     * @return EloquentBuilder
     */
    public function newModelBuilder($query)
    {
        if ($this->splitMode == self::SPLIT_MODE_NUM_AUTO) {
            return new NumericBuilder($query->useWritePdo(), $this->numericShards($query->getConnection()));
        }
        if ($this->splitIdFound !== null) {
            $query->useWritePdo();
            if (!$this->splitIdFound) {
                // 保留原条件供外层 EXISTS 重编译。只为本次查询包住后续 OR。
                $query->whereRaw('0 = 1');
                $query->grammar = (new MissingShardGrammar())->setTablePrefix($query->getGrammar()->getTablePrefix());
            }
        }
        return new EloquentBuilder($query);
    }

    //分表模式：0不分表1按年2按月3按日4按周5手动数量6自动数量  [分表]
    const SPLIT_MODE_NO    = 0;
    const SPLIT_MODE_YEAR  = 1;
    const SPLIT_MODE_MONTH = 2;
    const SPLIT_MODE_DAY   = 3;
    const SPLIT_MODE_WEEK  = 4;
    const SPLIT_MODE_NUM   = 5;
    const SPLIT_MODE_NUM_AUTO = 6;

    // 日期分表切换时给旧表的在途写入留出空间，不改写存量数据或接管 INSERT。
    protected int $splitIdReserve = 10000;

    // null 未按 ID 路由，false 无匹配或跨表重号。后者不能把更新落到猜测的表上。
    private ?bool $splitIdFound = null;

    //软删除时间字段
    const DELETED_AT = 'deleted_time';

    /**
     * 对应表名
     * @var string
     */
    protected ?string $table = null;


    /**
     * 表别名
     * @var string
     */
    protected $alias;

    /**
     * 表主键
     * @var string
     */
    protected string $primaryKey = 'id';

    /**
     * 对应表名(基础表名)[分表]
     * @var string
     */
    protected $baseTable;

    /**
     * 分表模式[分表]
     * @var string
     */
    protected $splitMode = self::SPLIT_MODE_NO;

    /**
     * 数量分表的单表 ID 区间大小(设置后不能再修改)[分表]
     * @var string
     */
    protected $splitMaxNum = 3000000;

    /**
     * 是否自动加别名
     * @var bool
     */
    public $isAlias = true;

    //不管理时间字段
    public bool $timestamps = false;

    /*
     * 当前表名（建新表时更新）[分表]
     * @var array
     */
    protected static $currTable = [];

    /*
     * 已存在表名（建新表时更新）[分表]
     * @var array
     */
    protected static $hasTable = [];

    /**
     * Create a new Model model instance.
     * @param array $attributes 初始属性
     * @param null|string $connection 数据连接名
     * @param null|string $tableName 指定分表后缀/表名
     * @param null|int|string $primaryId 分表路由用主键值
     */
    public function __construct(array $attributes = [], $connection = null, $tableName = null, $primaryId = null)
    {
        $connection && $this->setConnection($connection);

        if (empty($this->baseTable)) {
            $this->baseTable = $this->table ?? Str::snake(Str::pluralStudly(class_basename($this)));
        }
        if ($this->splitMode == self::SPLIT_MODE_NUM_AUTO) {
            // 未指定分表时先保留逻辑表名，执行查询或插入时再路由。
            $this->setTable($this->baseTable);
            if ($tableName !== null && $tableName !== '') {
                $this->setTable($this->numericShards()->named((string) $tableName));
            } elseif ($primaryId !== null) {
                $this->splitSetTableByPrimaryId($primaryId);
            }
        } elseif ($this->splitMode != self::SPLIT_MODE_NO) {
            $lookup = $primaryId !== null;
            $primaryId ??= $attributes[$this->primaryKey] ?? null;
            $explicit = $tableName !== null && $tableName !== '';
            if ($explicit) {
                $this->setTable($this->baseTable . '@' . $tableName);
            } elseif ($this->splitMode == self::SPLIT_MODE_NUM) {
                // 只取连接信息时无需查表。没有指定主键时，首次使用表名再选表。
                if ($primaryId) {
                    $this->setTable($this->splitGetTableByPrimaryIdModeNum($primaryId));
                } else {
                    $this->table = null;
                }
            } else {
                $this->setTable($this->splitGetCurrTableByTime());
                if ($lookup || $primaryId) {
                    $this->setTimeTableByPrimaryId($primaryId, $lookup);
                }
            }
            if ($this->table !== null) {
                $this->splitCheckInitTable($this->getTable(''), !$explicit && !$primaryId && $this->splitIdFound === null, $explicit);
            }
        }
        parent::__construct($attributes);
    }

    private function splitCheckInitTable(string $tableName, bool $current, bool $explicit = false): void
    {
        $connectionName = $this->getConnectionName();
        if (!preg_match('/^[A-Za-z0-9_@\-]+$/D', $tableName)) {
            Logger::systemLog('DB-SPLIT-ERROR')->error('Invalid split table name: ' . $tableName);
            return;
        }
        // 同一进程同一基表只由一个协程检查/创建。等待者醒来后复查自己的后缀。
        $key = 'split:' . $connectionName . ':' . $this->baseTable;
        while (empty(static::$hasTable[$connectionName][$tableName])) {
            // 先获取业务连接，避免持有进程锁时等待已由其他事务占用的连接池。
            $db = $this->getConnection();
            if (!Locker::lock($key)) {
                continue;
            }
            $missing = false;
            try {
                // 事务内连 information_schema 查询也可能提前建立 RR 快照，导致看不到随后创建的表。
                $inTransaction = $db->transactionLevel() || $db->getPdo()->inTransaction();
                if ($inTransaction || !$this->hasTable($db, $db->getTablePrefix() . $tableName)) {
                    $missing = !$inTransaction;
                    $this->createSplitTable($db, $tableName);
                }
                self::$hasTable[$connectionName][$tableName] = true;
            } catch (\Throwable $error) {
                if (!$this->isTableExistsError($error)) {
                    Logger::systemLog('DB-SPLIT-ERROR')->error($error->getMessage());
                    // 确认缺表又建不出时，让 withTable() 的调用方知道预建失败。其余情况表可能已存在，仍由后续读写决定。
                    if ($explicit && $missing) {
                        throw $error;
                    }
                    return;
                }
                self::$hasTable[$connectionName][$tableName] = true;
            } finally {
                Locker::unlock($key);
            }
        }
        if ($current) {
            self::$currTable[$connectionName][$this->baseTable] = $tableName;
        }
    }

    private function createSplitTable(ConnectionInterface $db, string $tableName): void
    {
        $prefix = $db->getTablePrefix();
        $physical = $prefix . $tableName;
        $base = $prefix . $this->baseTable;
        SplitTable::locked($db, $base, function ($ddl) use ($base, $physical, $tableName) {
            if ($this->hasTable($ddl, $physical)) {
                return;
            }

            if ($this->splitMode == self::SPLIT_MODE_NUM) {
                // @00001 承载 1..M，@00002 承载 M+1..2M。
                $number = (int) explode('@', $tableName)[1];
                $next = max(0, $number - 1) * $this->splitMaxNum + 1;
            } else {
                $next = $this->nextSplitId($ddl, $base);
            }
            SplitTable::create($ddl, $base, $physical, $next);
        });
    }

    private function numericShards(?ConnectionInterface $db = null): NumericShards
    {
        if (!$this->getIncrementing()) {
            throw new \LogicException('Automatic numeric shards require an incrementing model key');
        }
        return new NumericShards($db ?? $this->getConnection(), $this->baseTable, $this->getKeyName(), (int) $this->splitMaxNum);
    }

    protected function insertAndSetId(Builder $query, $attributes)
    {
        parent::insertAndSetId($query, $attributes);
        if ($this->splitMode == self::SPLIT_MODE_NUM_AUTO) {
            // created 事件和后续 save 必须使用刚写入的物理表。
            $this->splitSetTableByPrimaryId($this->getKey());
            $this->isAlias = true;
            $this->syncOriginalAttribute($this->getKeyName());
        }
    }

    private function nextSplitId(ConnectionInterface $ddl, string $base): int
    {
        // 只在本次独立建表连接上关闭 MySQL 8 的统计缓存。5.7 没有该变量。
        if ($ddl->selectOne("SHOW VARIABLES LIKE 'information_schema_stats_expiry'", [], false)) {
            $ddl->statement('SET SESSION information_schema_stats_expiry = 0');
        }
        $tables = $this->timeTables($ddl, $base);
        if (!$tables) {
            $row = (array) $ddl->selectOne(
                'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                [$base], false
            );
            return (int) ($row['AUTO_INCREMENT'] ?? 1);
        }
        // MySQL 8 尚未打开的空表可能返回 NULL，下一张表仍须从 1 起预留间隔。
        $next = max(1, (int) max($tables));
        // 兼容用单张旧空表预设起点的库。活跃表和连续预建的空表都需要错开起点。
        if (count($tables) === 1 && $next > 1) {
            $table = array_key_first($tables);
            $suffix = substr($table, strlen($base) + 1);
            if ($this->isPastPeriod($suffix) && !$ddl->selectOne("SELECT 1 FROM `$table` LIMIT 1", [], false)) {
                return $next;
            }
        }
        return $next + $this->splitIdReserve;
    }

    private function isPastPeriod(string $suffix): bool
    {
        $previous = match ((int) $this->splitMode) {
            self::SPLIT_MODE_YEAR => date('Y', strtotime('-1 year')),
            self::SPLIT_MODE_MONTH => date('Y-m', strtotime('first day of last month')),
            self::SPLIT_MODE_WEEK => date('o-W', strtotime('-1 week')),
            default => date('Y-m-d', strtotime('yesterday')),
        };
        return strlen($suffix) === strlen($previous) && preg_match('/^\d{4}(-\d{2}){0,2}$/D', $suffix)
            && $suffix < $previous;
    }

    /**
     * 判断异常是否为「表已存在」(MySQL 1050 / SQLSTATE 42S01)。
     * 配合 CREATE TABLE IF NOT EXISTS 作为双重保险：并发抢建时一律视为成功并继续。
     * @param \Throwable $e 建表异常
     */
    private function isTableExistsError(\Throwable $e): bool
    {
        if (stripos($e->getMessage(), 'already exists') !== false) {
            return true;
        }
        foreach ([$e, $e->getPrevious()] as $ex) {
            if ($ex instanceof \PDOException
                && is_array($ex->errorInfo ?? null)
                && ((int) ($ex->errorInfo[1] ?? 0)) === 1050) {
                return true;
            }
        }
        return false;
    }

    private function hasTable(ConnectionInterface $db, string $physical): bool
    {
        return (bool) $db->selectOne(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$physical], false
        );
    }

    /** 物理表名 => 当前自增值。按完整前缀匹配，避免 LIKE 将下划线当作通配符。 */
    private function timeTables(ConnectionInterface $db, string $base): array
    {
        $start = $base . '@';
        $rows = $db->select(
            "SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_TYPE = 'BASE TABLE' AND LEFT(TABLE_NAME, CHAR_LENGTH(?)) = ?",
            [$start, $start], false
        );
        $tables = [];
        foreach ($rows as $row) {
            $row = (array) $row;
            $name = $row['TABLE_NAME'];
            if (str_starts_with($name, $start) && preg_match('/^[a-zA-Z0-9_@-]+$/D', substr($name, strlen($start)))) {
                $tables[$name] = $row['AUTO_INCREMENT'];
            }
        }
        return $tables;
    }

    private function splitGetCurrTableByNum(): string
    {
        // 基表序号可能由其他进程推进。按写库实时自增值选表，不能永久复用当前进程的旧表名。
        // SHOW CREATE 不会像 information_schema 查询一样在建表前打开事务的 RR 快照。
        $base = $this->getPrefix() . $this->baseTable;
        try {
            $row = (array) $this->getConnection()->selectOne("SHOW CREATE TABLE `$base`", [], false);
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) !== 1146) {
                throw $e;
            }
            // 旧库可能只保留后缀表。沿用首表名，不尝试用缺失的模板建表。
            return $this->splitGetTableByPrimaryIdModeNum(1);
        }
        preg_match('/\n\) ENGINE=\S+ AUTO_INCREMENT=(\d+)/i', $row['Create Table'], $matches);
        $table = $this->splitGetTableByPrimaryIdModeNum($matches[1] ?? 1);
        $this->splitCheckInitTable($table, true);
        return $table;
    }

    private function splitGetCurrTableByTime()
    {
        $tableName = $this->baseTable . '@';
        if ($this->splitMode == self::SPLIT_MODE_YEAR) {
            $tableName .= date('Y');
        } elseif ($this->splitMode == self::SPLIT_MODE_MONTH) {
            $tableName .= date('Y-m');
        } elseif ($this->splitMode == self::SPLIT_MODE_DAY) {
            $tableName .= date('Y-m-d');
        } elseif ($this->splitMode == self::SPLIT_MODE_WEEK) {
            //ISO 周号必须配 ISO 周所属年份(o)：用日历年(Y)时年末/年初几天会算成上一年第 1 周等错误表名
            $tableName .= date('o-W');
        } else {
            $tableName = $this->baseTable;
        }
        return $tableName;
    }

    private function splitGetTableByPrimaryIdModeNum($primaryId)
    {
        $tableName = $this->baseTable . '@';
        $tableName .= sprintf("%05d", ceil($primaryId / $this->splitMaxNum));
        return $tableName;
    }

    private function setTimeTableByPrimaryId($primaryId, bool $lookup = true): void
    {
        // 显式选表必须唯一命中。仅在属性里带主键的 new Model(...) 仍可新增。
        $this->splitIdFound = $lookup ? false : null;
        $db = $this->getConnection();
        $prefix = (string) $this->getPrefix();
        $tables = $this->timeTables($db, $prefix . $this->baseTable);
        $key = $db->getQueryGrammar()->wrap($this->getKeyName());
        $match = null;
        // 自增值不能证明归属。用业务写连接按实际主键点查，事务中也能看到自己的写入。
        foreach (array_chunk(array_keys($tables), 64) as $batch) {
            $sql = [];
            $bindings = [];
            foreach ($batch as $table) {
                $sql[] = "SELECT ? AS shard FROM `$table` WHERE $key = ?";
                array_push($bindings, $table, $primaryId);
            }
            foreach ($db->select(implode(' UNION ALL ', $sql) . ' LIMIT 2', $bindings, false) as $row) {
                if ($match !== null) {
                    Logger::stdoutLog()->warning('Ambiguous split ID, use withTable() [{table}]', ['table' => $this->baseTable]);
                    return;
                }
                $match = substr(((array) $row)['shard'], strlen($prefix));
                $this->setTable($match);
                $this->splitIdFound = false;
                self::$hasTable[$this->getConnectionName()][$match] = true;
            }
        }
        if ($match !== null) {
            $this->splitIdFound = true;
        }
    }

    public function setTable($table)
    {
        $this->splitIdFound = null;
        return parent::setTable($table);
    }

    /**
     * 分表模型按主键值切换到对应物理表;非分表模型无操作。
     * @param int|string $primaryId 主键值
     * @return $this
     */
    public function splitSetTableByPrimaryId($primaryId)
    {
        if ($this->splitMode == self::SPLIT_MODE_NUM_AUTO) {
            $this->setTable($this->numericShards()->forId($primaryId));
        } elseif ($this->splitMode == self::SPLIT_MODE_NUM) {
            $table = $this->splitGetTableByPrimaryIdModeNum($primaryId);
            if ($this->table === null && $primaryId) {
                // 首次直接按 ID 选表时，和 query(null, $connection, $id) 一样初始化目标表。
                $this->splitCheckInitTable($table, false);
            }
            $this->setTable($table);
        } elseif (in_array($this->splitMode, [self::SPLIT_MODE_YEAR, self::SPLIT_MODE_MONTH, self::SPLIT_MODE_DAY, self::SPLIT_MODE_WEEK])) {
            $this->setTimeTableByPrimaryId($primaryId);
        }
        return $this;
    }

    /**
     * 按主键 id 路由到所属分表并查询单条(分表时按 id 反查表;非分表则查基表)。
     * @param int|string $primaryId 主键值
     * @param array $columns 查询字段
     * @param null|string $connection 数据连接名
     * @return static|null
     */
    public static function findById($primaryId, array $columns = ['*'], $connection = null)
    {
        $query = static::query(null, $connection, $primaryId);
        return $query->where($query->getModel()->getKeyName(), $primaryId)
                     ->first($columns);
    }

    /**
     * 按主键 id 路由到所属分表并更新该行。返回受影响行数。
     * 注:走查询构造器 update(会自动维护 updated_at),不触发模型 saving/updating 事件;
     * 需模型事件/钩子时请 findById 取出后再改属性 save。
     * @param int|string $primaryId 主键值
     * @param array $values 更新字段
     * @param null|string $connection 数据连接名
     * @return int
     */
    public static function updateById($primaryId, array $values, $connection = null)
    {
        $query = static::query(null, $connection, $primaryId);
        return $query->where($query->getModel()->getKeyName(), $primaryId)
                     ->update($values);
    }

    /**
     * 按主键 id 路由到所属分表并删除该行(软删模型则为软删)。返回受影响行数。
     * @param int|string $primaryId 主键值
     * @param null|string $connection 数据连接名
     * @return int
     */
    public static function deleteById($primaryId, $connection = null)
    {
        $query = static::query(null, $connection, $primaryId);
        return $query->where($query->getModel()->getKeyName(), $primaryId)
                     ->delete();
    }

    /**
     * Begin querying the model.
     * @param null|string $alias 指定别名，不指定则使用属性定义
     * @param null|string $connection 数据连接名，不指定则使用属性定义
     * @param null|int $primaryId 分表时使用，用于根据$primaryId定位所属的表
     * @param null|string $tableName 指定分表名/后缀
     * @return \Hyperf\Database\Model\Builder
     */
    public static function query($alias = null, $connection = null, $primaryId = null, $tableName = null)
    {
        $instance = new static([], $connection, $tableName, $primaryId);
        if (!empty($alias)) {
            $instance->setAlias($alias);
        }
        //IDE会提示类型不一致，忽略
        return $instance->newQuery();
    }

    /**
     * Begin querying the model on a given connection.
     *
     * @param null|string $connection 数据连接名，不指定则使用属性定义
     * @param null|string $alias 指定别名，不指定则使用属性定义
     * @param null|int $primaryId 分表时使用，用于根据$primaryId定位所属的表
     * @return \Hyperf\Database\Model\Builder
     */
    public static function on($connection = null, $alias = null, $primaryId = null)
    {
        return static::query($alias, $connection, $primaryId);
    }

    /**
     * 指定分表名查询。
     *
     * @param null|string $tableName 分表名/后缀,由分表初始化逻辑拼成实际表名
     * @param null|string $connection 数据连接名，不指定则使用属性定义
     * @param null|string $alias 指定别名，不指定则使用属性定义
     * @return \Hyperf\Database\Model\Builder
     */
    public static function withTable($tableName, $connection = null, $alias = null)
    {
        return static::query($alias, $connection, null, $tableName);
    }

    /**
     * Begin querying the model on the write connection.
     * @param null|string $connection 数据连接名，不指定则使用属性定义
     * @param null|string $alias 指定别名，不指定则使用属性定义
     * @return Builder<static>
     */
    public static function onWriteConnection($connection = null, $alias = null)
    {
        return static::query($alias, $connection)
                     ->useWritePdo();
    }

    /**
     * Get all of the models from the database.
     *
     * @param array|mixed $columns
     * @param null|string $connection 数据连接名，不指定则使用属性定义
     * @return \Hyperf\Database\Model\Collection|static[]
     */
    public static function all($columns = ['*'], $connection = null)
    {
        return static::query(null, $connection)
                     ->get(is_array($columns) ? $columns : func_get_args());
    }

    /**
     * Begin querying a model with eager loading.
     *
     * @param array|string $relations
     * @param null|string $connection 数据连接名，不指定则使用属性定义
     * @return \Hyperf\Database\Model\Builder|static
     */
    public static function with($relations, $connection = null)
    {
        return static::query(null, $connection)
                     ->with(is_string($relations) ? func_get_args() : $relations);
    }

    /**
     * 设置别名
     * @param string $alias
     * @return $this
     */
    public function setAlias($alias)
    {
        $this->alias = $alias;

        return $this;
    }

    /**
     * 获取别名
     * @return string
     */
    public function getAlias()
    {
        return $this->alias ?? '';
    }

    /**
     * 静态方法获取表名，主要用于join类的方法，不在代码里直接写表名
     * @param null|string $alias 指定别名
     * @return string
     */
    public static function tableName($alias = null)
    {
        $model = new static();
        if ($model->splitMode == self::SPLIT_MODE_NUM_AUTO) {
            $model->setTable($model->numericShards()->current() ?? throw new \LogicException('No numeric shard yet'));
        }
        return $model->getTable($alias);
    }

    /**
     * 构造 insert on duplicate update 的 values(`column`) 更新表达式。
     * @param array $item 待更新字段名集合,字段名会做白名单校验
     * @return array<string,\Hyperf\Database\Query\Expression>
     */
    public static function insertOnDuplicateVal($item)
    {
        $data = [];
        foreach ($item as $k => $v) {
            //列名无法用绑定参数,作为 public helper 防标识符注入:白名单校验后再反引号包裹拼 raw。
            if (!preg_match('/^[A-Za-z0-9_]+$/', (string) $k)) {
                throw new \InvalidArgumentException('insertOnDuplicateVal: illegal column name [' . $k . ']');
            }
            $data[$k] = Db::raw('values(`' . $k . '`)');
        }
        return $data;
    }

    /**
     * 获取表名，可重新指定别名
     * @param null|string $alias 指定别名
     * @return string
     */
    public function getTable($alias = null): string
    {
        if ($this->table === null && $this->splitMode == self::SPLIT_MODE_NUM) {
            $this->setTable($this->splitGetCurrTableByNum());
        }
        $table = $this->table ?? Str::snake(Str::pluralStudly(class_basename($this)));
        if ($this->isAlias) {
            $alias = $alias ?? $this->alias;
            if (!empty($alias)) {
                $table = $table . ' as ' . $alias;
            }
        }
        return $table;
    }

    /**
     * 获取当前连接的表前缀。
     */
    public function getPrefix()
    {
        $tablePrefix = config('databases.' . $this->getConnectionName() . '.prefix');
        return $tablePrefix;
    }

    /**
     * 获取当前连接的数据库名。
     */
    public function getDataBase()
    {
        $database = config('databases.' . $this->getConnectionName() . '.database');
        return $database;
    }

    /**
     * 方法重写，兼容别名功能
     * @param string $column
     * @return string
     */
    public function qualifyColumn($column)
    {
        if (Str::contains($column, '.')) {
            return $column;
        }
        if (empty($this->alias)) {
            $this->alias = $this->splitMode == self::SPLIT_MODE_NUM ? $this->getTable('') : $this->table;
        }

        return $this->alias . '.' . $column;
    }

    /**
     * Save the model to the database.
     * @param array $options 保存选项
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            $this->isAlias = true;
        } else {
            $this->isAlias = false;
        }

        return parent::save($options);
    }

    protected function performInsert(Builder $query)
    {
        if ($this->splitIdFound !== false) {
            return parent::performInsert($query);
        }
        // 手动选表未命中后仍可新增，created 中再次保存也应指向刚插入的行。
        $this->splitIdFound = null;
        try {
            return parent::performInsert($query);
        } finally {
            if (!$this->exists) {
                $this->splitIdFound = false;
            }
        }
    }

    /**
     * Create a new instance of the given model.
     *
     * @param array $attributes
     * @param bool $exists
     * @return static
     */
    public function newInstance($attributes = [], $exists = false)
    {
        $auto = $this->splitMode == self::SPLIT_MODE_NUM_AUTO;
        if (!$auto && $this->splitMode != self::SPLIT_MODE_NO) {
            $suffix = explode('@', $this->table ?? $this->getTable(''), 2)[1] ?? null;
        }
        if (isset($suffix)) {
            // 框架默认先 new static() 后才切换连接和表名，水合历史行时会误建默认库的当前表。
            $model = new static((array) $attributes, $this->getConnectionName(), $suffix);
            $model->exists = $exists;
            $model->mergeCasts($this->casts);
        } else {
            $model = parent::newInstance($attributes, $exists);
            // 框架复制 getTable()，不能把 AS 别名存进物理表名，也不能改变原模型的别名开关。
            if ($this->alias) {
                $model->setTable($this->getTable(''));
            }
        }
        // cursor() 直接水合已有行。create() 和 hydrate() 的中间实例沿用原有规则。
        if ($exists || $auto) {
            $model->setAlias($this->alias);
        }
        return $model;
    }

}
