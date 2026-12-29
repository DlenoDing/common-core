<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Model;

use Closure;
use Hyperf\Database\Query\Builder as Query;
use Hyperf\Stringable\Str;
use LogicException;

/** @internal 只有 SPLIT_MODE_NUM_AUTO 使用这个构造器。 */
final class NumericBuilder extends EloquentBuilder
{
    public function __construct(Query $query, private NumericShards $shards)
    {
        parent::__construct($query);
    }

    /** 仅从必要的主键等值条件推断表。OR、范围、业务字段都不能证明数据在哪张表。 */
    private function ids(array $wheres): ?array
    {
        if (array_any($wheres, static fn ($where) => !in_array($where['boolean'], ['and', 'and not'], true))) {
            return null;
        }
        $key = $this->shards->key;
        $prefix = $this->alias() . '.';
        foreach ($wheres as $where) {
            if ($where['boolean'] === 'and not') {
                continue;
            }
            if ($where['type'] === 'Nested') {
                $ids = $this->ids($where['query']->wheres);
                if ($ids !== null) {
                    return $ids;
                }
            }
            $column = $where['column'] ?? null;
            if (!is_string($column) || strcasecmp(Str::chopStart($column, $prefix), $key) !== 0) {
                continue;
            }
            if ($where['type'] === 'Basic' && $where['operator'] === '=' && is_scalar($where['value'])) {
                return [$where['value']];
            }
            if (in_array($where['type'], ['In', 'InRaw'], true) && !array_filter($where['values'], 'is_object')) {
                return $where['values'];
            }
        }
        return null;
    }

    /** 物理表 => 本表 ID。显式选表固定在原表。 */
    private function targets(bool $write = false): array
    {
        $currentRead = $write || $this->query->lock !== null;
        $name = $this->model->getTable('');
        $ids = $this->ids($this->query->wheres);
        // 已水合对象可通过 newQuery() 和 Collection::fresh() 发起其他 ID 的查询。
        if (str_starts_with($name, $this->shards->base . '@') && (!$this->model->exists || $ids === null)) {
            return $this->shards->existing([$name => []], $currentRead);
        }
        if ($ids === null) {
            $table = $this->shards->current($currentRead);
            return $table ? [$table => []] : [];
        }
        if (!$ids) {
            return [];
        }
        $groups = [];
        foreach ($ids as $id) {
            $groups[$this->shards->forId($id)][] = (int) $id;
        }
        return $this->shards->existing($groups, $currentRead);
    }

    /** 把原生筛选当成一个条件，避免其中的 OR 绕开主键限制或软删范围。 */
    public function whereRaw($sql, $bindings = [], $boolean = 'and')
    {
        $this->query->whereRaw("($sql)", $bindings, $boolean);
        return $this;
    }

    private function alias(): string
    {
        return $this->model->getAlias() ?: $this->model->getTable('');
    }

    private function physical(string $table): Query
    {
        $alias = $this->alias();
        return (clone $this->query)->from($table === $alias ? $table : "$table as $alias");
    }

    /** 多表按主键分组点查，再由原查询统一应用作用域、筛选、排序、分页和聚合。 */
    private function selectQuery(array $targets): Query
    {
        if (!$targets) {
            // 让 MySQL 处理空集。无分组聚合仍可返回一行，例如 COUNT(*) = 0。
            return $this->physical($this->shards->base)->whereRaw('0 = 1');
        }
        if (count($targets) === 1) {
            return $this->physical(array_key_first($targets));
        }
        if ($this->query->lock !== null) {
            throw new LogicException('Lock each numeric shard separately');
        }
        $union = null;
        foreach ($targets as $name => $ids) {
            $part = $this->query->newQuery()->from($name)->whereIntegerInRaw($this->shards->key, $ids);
            $union = $union ? $union->unionAll($part) : $part;
        }
        return (clone $this->query)->fromSub($union, $this->alias());
    }

    public function toBase()
    {
        $builder = $this->applyScopes();
        return $builder->selectQuery($builder->targets());
    }

    public function getModels($columns = ['*'])
    {
        $targets = $this->targets();
        $rows = $this->selectQuery($targets)->get($columns);
        return iterator_to_array($this->models($rows, $targets), false);
    }

    public function cursor()
    {
        $builder = $this->applyScopes();
        $targets = $builder->targets();
        yield from $builder->models($builder->selectQuery($targets)->cursor(), $targets);
    }

    private function models(iterable $rows, array $targets): \Generator
    {
        $model = clone $this->model;
        $table = count($targets) === 1 && !$this->query->unions ? array_key_first($targets) : null;
        foreach ($rows as $row) {
            $data = (array) $row;
            $id = $data[$this->shards->key] ?? null;
            $model->setTable($table ?? ($id === null ? $this->shards->base : $this->shards->forId($id)));
            yield $model->newFromBuilder($data);
        }
    }

    private function checkColumns(array $values): void
    {
        foreach (array_keys($values) as $column) {
            $parts = explode('.', explode('->', $column, 2)[0]);
            if (strcasecmp(end($parts), $this->shards->key) === 0) {
                throw new LogicException('Cannot assign a numeric shard primary key');
            }
        }
    }

    /** 在建立业务事务快照之前准备当前可写表，不预占 ID。 */
    public function prepareForInsert(): string
    {
        return $this->shards->writable($this->model->getTable(''))[0];
    }

    public function insert(array $values): bool
    {
        if (!$values) {
            return true;
        }
        $rows = is_array(reset($values)) ? array_values($values) : [$values];
        foreach ($rows as $index => $row) {
            $this->checkColumns($row);
            ksort($row);
            $rows[$index] = $row;
            if (array_keys($row) !== array_keys($rows[0])) {
                throw new LogicException('All numeric shard rows must have the same columns');
            }
        }
        $this->shards->insert($rows, $this->model->getTable(''));
        return true;
    }

    public function insertGetId(array $values, $sequence = null): int
    {
        $this->checkColumns($values);
        return $this->shards->insert([$values], $this->model->getTable(''));
    }

    private function mutate(Closure $write, bool $force = false): int
    {
        if ($this->model->isDirty($this->shards->key)) {
            throw new LogicException('Cannot write through a changed numeric shard primary key');
        }
        $builder = $force ? $this : $this->applyScopes();
        $targets = $builder->targets(true);
        if (!$targets) {
            return 0;
        }
        ModelQuery::guardWrite($builder->query);
        if (count($targets) === 1) {
            return $write($builder->physical(array_key_first($targets)));
        }
        if ($builder->query->limit !== null || $builder->query->offset !== null) {
            throw new LogicException('Cannot limit a multi-shard write');
        }
        ksort($targets, SORT_NATURAL);
        return $this->shards->batch(function () use ($builder, $targets, $write) {
            $affected = 0;
            foreach ($targets as $table => $ids) {
                $query = $builder->physical($table);
                // 将原条件作为整体保留，跨表写入额外限定本表的主键集合。
                $query->wheres = [];
                $query->setBindings([])->addNestedWhereQuery($builder->query)
                    ->whereIntegerInRaw($builder->alias() . '.' . $this->shards->key, $ids);
                $affected += $write($query);
            }
            return $affected;
        });
    }

    public function update(array $values)
    {
        $this->checkColumns($values);
        $values = $this->addUpdatedAtColumn($values);
        return $this->mutate(fn ($query) => $query->update($values));
    }

    public function touch(?string $column = null): false|int
    {
        $column ??= $this->model->usesTimestamps() ? $this->model->getUpdatedAtColumn() : null;
        return $column ? $this->update([$column => $this->model->freshTimestamp()]) : false;
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        return $this->incrementEach([$column => $amount], $extra);
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        return $this->decrementEach([$column => $amount], $extra);
    }

    public function incrementEach(array $columns, array $extra = []): int
    {
        $this->checkColumns($columns + $extra);
        return $this->mutate(fn ($query) => $query->incrementEach($columns, $this->addUpdatedAtColumn($extra)));
    }

    public function decrementEach(array $columns, array $extra = []): int
    {
        $this->checkColumns($columns + $extra);
        return $this->mutate(fn ($query) => $query->decrementEach($columns, $this->addUpdatedAtColumn($extra)));
    }

    public function delete()
    {
        return isset($this->onDelete) ? ($this->onDelete)($this) : $this->remove(false);
    }

    public function forceDelete()
    {
        return $this->remove(true);
    }

    private function remove(bool $force): int
    {
        return $this->mutate(fn (Query $query) => $this->deleteRows($query), $force);
    }

    public function __call(string $method, array $parameters): mixed
    {
        if (in_array(strtolower($method), [
            'upsert', 'insertorignore', 'insertusing', 'insertorignoreusing', 'updateorinsert', 'truncate',
        ], true)) {
            throw new LogicException("$method is not supported on automatic numeric shards");
        }
        return parent::__call($method, $parameters);
    }

    public function insertOnDuplicate(array $values, array $value)
    {
        throw new LogicException('Duplicate-key inserts cannot be routed across numeric shards');
    }

    public function firstOrCreate(array $attributes, array $values = [])
    {
        throw new LogicException('Business keys are not unique across numeric shards');
    }

    public function createOrFirst(array $attributes = [], array $values = [])
    {
        return $this->firstOrCreate($attributes, $values);
    }

    public function updateOrCreate(array $attributes, array $values = [])
    {
        return $this->firstOrCreate($attributes, $values);
    }
}
