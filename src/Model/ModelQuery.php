<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Model;

use Hyperf\Contract\LengthAwarePaginatorInterface;
use Hyperf\Database\Query\Builder;
use Hyperf\Database\Query\Grammars\MySqlGrammar;
use LogicException;

/** @internal 仅用于 BaseModel，普通 Db::table() 不受影响。 */
class ModelQuery extends Builder
{
    // Hyperf 为 GROUP BY / HAVING 另建外层计数查询，沿用列表的读写库选择。
    public function newQuery()
    {
        $query = parent::newQuery();
        $query->useWritePdo = $this->useWritePdo;
        return $query;
    }

    // 框架统计 UNION 时会清掉首分支的限量，却保留联合结果的分页。
    // 排序不影响行数，连同绑定原样保留，避免占位符与参数数量不一致。
    public function getCountForPagination($columns = ['*'])
    {
        if (!$this->unions) {
            return parent::getCountForPagination($columns);
        }
        $query = clone $this;
        $query->unionLimit = $query->unionOffset = null;
        // 首分支可能带有未命中分表的语法，外层统计不能沿用。
        $count = $this->connection->query();
        $count->useWritePdo = $this->useWritePdo;
        return $count->fromSub($query, 'aggregate_table')->count($columns);
    }

    // 框架统计时不传选列，联合查询的各分支列数可能因此不一致。
    public function paginate($perPage = 15, $columns = ['*'], $pageName = 'page', $page = null): LengthAwarePaginatorInterface
    {
        if ($this->unions && $this->columns === null) {
            return (clone $this)->select($columns)->paginate($perPage, $columns, $pageName, $page);
        }
        return parent::paginate($perPage, $columns, $pageName, $page);
    }

    // MySQL 写语句会丢掉顶层 UNION 及其分页，或忽略 OFFSET。限量硬删改写查询前也要检查。
    public static function guardWrite(Builder $query): void
    {
        if (($query->unions || $query->offset > 0) && $query->getGrammar() instanceof MySqlGrammar) {
            throw new LogicException('Cannot write rows with UNION or a positive offset');
        }
    }

    // 模型更新、软删、touch 和自增自减最终都通过这里。
    public function update(array $values)
    {
        self::guardWrite($this);
        // MySQL UPDATE 不编译 HAVING。分组硬删会保留此条件，不能在 guardWrite 中拦截。
        if ($this->havings && $this->getGrammar() instanceof MySqlGrammar) {
            throw new LogicException('Cannot update rows with HAVING');
        }
        return parent::update($values);
    }

    // 父类用 instanceof static 判断子查询，派生后仍需接受 Db::table() 返回的原生 Builder。
    protected function isQueryable($value)
    {
        return $value instanceof Builder || parent::isQueryable($value);
    }
}
