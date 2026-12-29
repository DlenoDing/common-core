<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Model;

use Closure;
use Hyperf\Collection\Arr;
use Hyperf\Coroutine\Locker;
use Hyperf\Database\ConnectionInterface;
use Hyperf\Database\Query\Expression;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;

/** @internal 固定 ID 区间。进程只缓存已存在的表号，绝不缓存下一个 ID。 */
final class NumericShards
{
    private static array $groups = [];

    private string $physical;
    private string $group;

    public function __construct(
        private ConnectionInterface $db,
        public readonly string $base,
        public readonly string $key,
        private int $size
    ) {
        $this->physical = $db->getTablePrefix() . $base;
        if ($size < 1 || !preg_match('/^[\w-]+$/D', $this->physical) || !preg_match('/^\w+$/D', $key)) {
            throw new InvalidArgumentException('Invalid numeric shard configuration');
        }
        $this->group = serialize([$db->getName(), $db->getConfig('host'), $db->getConfig('port'), $db->getDatabaseName(), $this->physical]);
    }

    private function suffix(int $number): string
    {
        return str_pad((string) $number, self::$groups[$this->group]['width'], '0', STR_PAD_LEFT);
    }

    private function name(int $number): string
    {
        return $this->base . '@' . $this->suffix($number);
    }

    /** 同进程同表组只开一条建表连接。等待者醒来后由调用方循环重查。 */
    private function withDdlLock(Closure $work): void
    {
        if (!Locker::lock($this->group)) {
            return;
        }
        try {
            SplitTable::locked($this->db, $this->physical, $work);
        } finally {
            Locker::unlock($this->group);
        }
    }

    /** 冷启动按数字恢复连续表组。独立连接检查模板、旧表和边界，不打开业务事务的读快照。 */
    private function load(): int
    {
        while (!isset(self::$groups[$this->group])) {
            $this->withDdlLock($this->initialize(...));
        }
        $group = self::$groups[$this->group];
        if ($group['size'] !== $this->size || $group['key'] !== $this->key) {
            throw new LogicException("Inconsistent numeric shard configuration: $this->base");
        }
        return $group['last'];
    }

    private function initialize(ConnectionInterface $ddl): void
    {
        $this->next($ddl, $this->base);
        if ($ddl->table($this->base)->useWritePdo()->exists()) {
            throw new LogicException("Numeric shard template must be empty: $this->base");
        }
        $tables = $this->tables($ddl, '%');
        $width = isset($tables[$this->physical . '@00001']) ? 5 : 6;
        for ($i = 1; $i <= count($tables); ++$i) {
            $table = $this->physical . '@' . str_pad((string) $i, $width, '0', STR_PAD_LEFT);
            if (!isset($tables[$table])) {
                throw new LogicException("Non-contiguous or mixed numeric shards: $table");
            }
            $row = (array) $ddl->selectOne("SELECT MIN(`$this->key`) lo, MAX(`$this->key`) hi FROM `$table`", [], false);
            if ($row['lo'] !== null && ($row['lo'] <= ($i - 1) * $this->size || $row['hi'] > $i * $this->size)) {
                throw new LogicException("ID outside numeric shard: $table");
            }
        }
        self::$groups[$this->group] = ['width' => $width, 'last' => count($tables), 'size' => $this->size, 'key' => $this->key];
    }

    private function tables(ConnectionInterface $db, string $suffix): array
    {
        $pattern = str_replace('_', '\\_', $this->physical) . '@' . $suffix;
        $tables = [];
        foreach ($db->select("SHOW TABLES LIKE '$pattern'", [], false) as $row) {
            $tables[current((array) $row)] = true;
        }
        return $tables;
    }

    private function hasTable(int $number, bool $currentRead): bool
    {
        $suffix = $this->suffix($number);
        if (!$currentRead || !$this->db->transactionLevel()) {
            return (bool) $this->tables($this->db, $suffix);
        }
        // MySQL 8 的 SHOW TABLES 会在等行锁之前建立 RR 快照。正常缺表不计入连接错误。
        try {
            $this->db->getPdo()->query("SHOW CREATE TABLE `$this->physical@$suffix`")->closeCursor();
            return true;
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1146) {
                throw $e;
            }
            return false;
        }
    }

    private function last(bool $currentRead): int
    {
        $last = $this->load();
        // 其他进程可能已切表。已封表即使删空或重启后自增回落也不能重新写。
        while ($this->hasTable($last + 1, $currentRead)) {
            $last = max($last + 1, self::$groups[$this->group]['last']);
            self::$groups[$this->group]['last'] = $last;
        }
        return max($last, self::$groups[$this->group]['last']);
    }

    public function current(bool $currentRead = false): ?string
    {
        $last = $this->last($currentRead);
        return $last ? $this->name($last) : null;
    }

    public function forId(mixed $id): string
    {
        $this->load();
        if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int) $id < 1) {
            return $this->name(0);
        }
        return $this->name(intdiv((int) $id - 1, $this->size) + 1);
    }

    public function named(string $suffix): string
    {
        $this->load();
        if (!ctype_digit($suffix) || (int) $suffix < 1) {
            throw new InvalidArgumentException('Invalid numeric shard suffix');
        }
        return $this->name((int) $suffix);
    }

    /** 同一批未知主键只刷新一次末表。 */
    public function existing(array $groups, bool $currentRead): array
    {
        $last = $this->load();
        $refreshed = false;
        foreach ($groups as $name => $_) {
            $number = (int) (explode('@', $name, 2)[1] ?? 0);
            if ($number > $last && !$refreshed) {
                $last = $this->last($currentRead);
                $refreshed = true;
            }
            if ($number < 1 || $number > $last || $name !== $this->name($number)) {
                unset($groups[$name]);
            }
        }
        return $groups;
    }

    /** MySQL 8 的 information_schema 统计值可能过期，MAX(id) 也不包含回滚消耗的号位。 */
    private function next(ConnectionInterface $db, string $table): int
    {
        $physical = $db->getTablePrefix() . $table;
        $row = (array) $db->selectOne("SHOW CREATE TABLE `$physical`", [], false);
        $sql = $row['Create Table'];
        if (!preg_match('/^\) ENGINE=InnoDB\b(.*)$/mi', $sql, $options)
            || !preg_match("/^  `$this->key` .+ AUTO_INCREMENT\b/mi", $sql)
            || !str_contains($sql, "PRIMARY KEY (`$this->key`)")) {
            throw new LogicException("Expected an InnoDB AUTO_INCREMENT primary key: $physical");
        }
        preg_match('/^ AUTO_INCREMENT=(\d+)/i', $options[1], $match);
        return (int) ($match[1] ?? 1);
    }

    /** 只允许创建第一表或当前表的直接后继。MySQL 5.7 重启后空表可能从 1 开始。 */
    private function prepare(int $number): void
    {
        $this->withDdlLock(function ($ddl) use ($number) {
            $name = $this->name($number);
            $physical = $ddl->getTablePrefix() . $name;
            $start = ($number - 1) * $this->size + 1;
            if (!$this->tables($ddl, $this->suffix($number))) {
                if ($number > 1 && $this->next($ddl, $this->name($number - 1)) < $start) {
                    throw new LogicException("Previous numeric shard still has space: $name");
                }
                SplitTable::create($ddl, $this->physical, $physical, $start);
            } elseif ($this->next($ddl, $name) < $start) {
                $ddl->statement('SET SESSION lock_wait_timeout = 3');
                if ($ddl->table($name)->useWritePdo()->exists()) {
                    throw new LogicException("Invalid AUTO_INCREMENT on non-empty shard: $name");
                }
                $ddl->statement("ALTER TABLE `$physical` AUTO_INCREMENT = $start");
            }
            self::$groups[$this->group]['last'] = max($number, self::$groups[$this->group]['last']);
        });
    }

    /** 显式选表和 5.7 自增值可能回落时，先确认其他进程是否已切表。 */
    public function writable(string $requested): array
    {
        $legacy = version_compare($this->db->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION), '8.0', '<');
        while (true) {
            $number = ($legacy || $requested !== $this->base) ? $this->last(true) : $this->load();
            $upper = $number * $this->size;
            $next = $number ? $this->next($this->db, $this->name($number)) : 1;
            if ($requested !== $this->base && (!$number || $requested !== $this->name($number) || $next > $upper)) {
                throw new LogicException('Cannot append to a missing or closed numeric shard');
            }
            if ($next > $upper || $next <= $upper - $this->size) {
                $this->prepare($next > $upper ? $number + 1 : $number);
                continue;
            }
            return [$this->name($number), $next, $upper];
        }
    }

    public function insert(array $rows, string $requested): int
    {
        $settings = (array) $this->db->selectOne('SELECT @@auto_increment_increment step_size, @@auto_increment_offset first_id', [], false);
        if ($settings['step_size'] != 1 || $settings['first_id'] != 1) {
            throw new LogicException('Numeric shards require AUTO_INCREMENT increment and offset of 1');
        }
        $batch = function () use ($rows, $requested) {
            $limit = min(500, intdiv(65535, max(1, count($rows[0]))));
            if (!$limit) {
                throw new InvalidArgumentException('Too many columns for a MySQL insert');
            }
            $first = null;
            for ($offset = 0; $offset < count($rows);) {
                [$table, $next, $upper] = $this->writable($requested);
                $part = array_slice($rows, $offset, min($limit, $upper - $next + 1));
                $id = $this->writePart($table, $part, $upper);
                if ($id !== null) {
                    $first ??= $id;
                    $offset += count($part);
                }
            }
            return $first;
        };
        return count($rows) === 1 ? $batch() : $this->batch($batch);
    }

    /** Hyperf 将 1205 当作死锁跳过嵌套回滚，但 MySQL 默认只回滚超时语句。 */
    public function batch(Closure $write): int
    {
        if (!$this->db->transactionLevel() || $this->db->scalar('SELECT @@innodb_rollback_on_timeout', [], false)) {
            return $this->db->transaction($write);
        }
        $rollback = null;
        try {
            return $this->db->transaction(static function () use ($write, &$rollback) {
                try {
                    return $write();
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? null) !== 1205) {
                        throw $e;
                    }
                    // 让框架回退本批保存点，完成后恢复原始异常。
                    $rollback = new RuntimeException('Roll back numeric shard batch', previous: $e);
                    throw $rollback;
                }
            });
        } catch (RuntimeException $e) {
            throw $e === $rollback ? $e->getPrevious() : $e;
        }
    }

    /** 并发争用表尾时，以实际首号为准。只在本段已经回滚后重选表，不重放其他错误或模型事件。 */
    private function writePart(string $table, array $rows, int $upper): ?int
    {
        $overflow = new \OverflowException();
        try {
            return $this->db->transaction(function () use ($table, $rows, $upper, $overflow) {
                $query = $this->db->table($table);
                $sql = $query->getGrammar()->compileInsert($query, $rows);
                $values = array_filter(Arr::flatten($rows, 1), static fn ($value) => !$value instanceof Expression);
                $count = $this->db->affectingStatement($sql, $query->castBindings($values));
                $id = (int) $this->db->getPdo()->lastInsertId();
                if ($count !== count($rows) || $id <= $upper - $this->size) {
                    throw new RuntimeException("Unexpected numeric shard insert: $table");
                }
                if ($id + $count - 1 > $upper) {
                    throw $overflow;
                }
                return $id;
            });
        } catch (\OverflowException $e) {
            if ($e !== $overflow) {
                throw $e;
            }
            return null;
        }
    }
}
