<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Model;

use Closure;
use Dleno\CommonCore\Conf\RpcContextConf;
use Hyperf\Collection\Arr;
use Hyperf\Contract\LengthAwarePaginatorInterface;
use Hyperf\Database\Model\Builder;
use Hyperf\Database\Model\SoftDeletingScope;
use Hyperf\Database\Query\Builder as QueryBuilder;
use Hyperf\Database\Query\Expression;
use Hyperf\Database\Query\Grammars\Grammar;
use Hyperf\Database\Query\Grammars\MySqlGrammar;
use Hyperf\DbConnection\Db;
use Hyperf\Paginator\Paginator;
use Hyperf\Stringable\Str;

use function Hyperf\Collection\collect;

/**
 * 项目自定义模型查询构造器。
 *
 * **继承**框架 Builder(享受框架后续修复/安全补丁),在此叠加项目自定义方法与 alias 行为；
 * 由 {@see BaseModel::newModelBuilder()} 注入(Hyperf 的构造器工厂钩子),BaseModel 用 `@mixin` 指向本类 → IDE 可提示这些方法。
 * (替代原 class_map 整类 fork:仅保留增量,不再冻结框架。)
 *
 * @method BaseModel getModel()    复刻原 fork 的 getModel() @return BaseModel|TModel(令自定义方法里 model 专有方法 IDE 可见)
 */
class EloquentBuilder extends Builder
{
    // 按顶层逗号拆分选列和分组项，跳过引号内容和嵌套括号。
    private const LIST_SEPARATOR = <<<'REGEX'
        ~(
            '(?:[^'\\]++|\\.|'')*' | "(?:[^"\\]++|\\.|"")*" | `(?:[^`]++|``)*`
            | \( (?: [^'"`()]++ | (?1) )* \)
        ) (*SKIP)(*F) | \s*,\s*~x
        REGEX;

    /**
     * 复刻原 fork：把 model 类型标成 BaseModel,使 pager/mypaginate 里 `$this->model->getPerPage()` 等
     * 模型专有方法 IDE 可见、类型正确(运行期不变,仅 docblock)。
     * @var BaseModel
     */
    protected $model;

    private ?Closure $softDelete = null;

    public function __call(string $method, array $parameters): mixed
    {
        // Hyperf 默认把批量增减直接转给底层查询。应用全局作用域，保留宏、同名 scope 和链式返回值。
        if ($this->scopes && in_array(strtolower($method), ['incrementeach', 'decrementeach'], true)
            && !$this->hasMacro($method) && !static::hasGlobalMacro($method)
            && !method_exists($this->model, 'scope' . ucfirst($method))) {
            $this->toBase()->{$method}(...$parameters);
            return $this;
        }

        $insertMethods = [
            'insert',
            'insertGetId',
        ];
        $isInsertMethod = in_array($method, $insertMethods, true);
        $aliasState     = true;
        //插入操作不使用别名
        if ($isInsertMethod) {
            $model          = $this->getModel();
            $aliasState     = $model->isAlias;
            $model->isAlias = false;
            $this->setModel($model);
        }
        try {
            $object = parent::__call($method, $parameters);
        } finally {
            //执行完成后恢复别名;异常时也不能把临时状态泄漏到同一个 builder 实例。
            if ($isInsertMethod) {
                $model          = $this->getModel();
                $model->isAlias = $aliasState;
                $this->setModel($model);
            }
        }
        if (!$object instanceof Builder) {
            return $object;
        }
        return $this;
    }

    public function withGlobalScope($identifier, $scope)
    {
        parent::withGlobalScope($identifier, $scope);
        // withTrashed() 会移除作用域，但保留软删回调。应用另设的 onDelete 仍接收物理表。
        if ($scope instanceof SoftDeletingScope) {
            $this->softDelete = $this->onDelete;
        }
        return $this;
    }

    public function delete()
    {
        $table = $this->model->getTable('');
        if (!isset($this->onDelete)) {
            return $this->deleteRows($this->toBase(), $table);
        }
        if (!$table || $this->query->from === $table) {
            return parent::delete();
        }

        $builder = clone $this;
        if ($this->onDelete !== $this->softDelete || !$this->usesDeleteAlias($builder->query, $table, true)) {
            $builder->query->from($table);
        }
        return ($this->onDelete)($builder);
    }

    public function forceDelete()
    {
        return $this->deleteRows($this->query);
    }

    private function usesDeleteAlias(QueryBuilder $query, string $table, bool $soft = false): bool
    {
        $grammar = $query->getGrammar();
        if (!$grammar instanceof MySqlGrammar || !is_string($query->from)) {
            return false;
        }
        [$name, $alias] = preg_split('/\s+as\s+/i', $query->from, 2) + [1 => null];
        if ($name !== $table || !$alias || $alias === $table) {
            return false;
        }
        if ($soft && array_any($this->scopes, static fn ($scope) => $scope instanceof SoftDeletingScope)) {
            return true; // 软删作用域稍后会追加带别名的 deleted_time 条件。
        }

        // 旧调用即使声明了别名，也可能只用裸列或原表名。只检查带占位符的 SQL，不改写条件。
        $sql = $query->toSql();
        $prefix = $grammar->getTablePrefix();
        $uses = static fn ($name) => preg_match('/(?<![\w`.@])`?' . preg_quote($prefix . $name, '/') . '`?\s*\./i', $sql);
        // 自联表可能同时引用两个名字。若子查询也声明了同名别名，优先兼容外层原表名。
        return $uses($alias) && (!$uses($table) || substr_count($sql, ' as ' . $grammar->wrapTable($alias)) === 1);
    }

    /** 对已经定位到物理表的查询执行硬删。只有普通 delete() 需要还原模型表。 */
    protected function deleteRows(QueryBuilder $query, ?string $modelTable = null): int
    {
        ModelQuery::guardWrite($query);
        if ($modelTable && $query->from !== $modelTable && !$this->usesDeleteAlias($query, $modelTable)) {
            $query = (clone $query)->from($modelTable);
        }
        $grouped = $query->groups || $query->havings;
        $aliased = is_string($query->from) && stripos($query->from, ' as ') !== false;
        if ((!$aliased && !isset($query->joins) && !$grouped) || !$query->getGrammar() instanceof MySqlGrammar) {
            return $query->delete();
        }

        $query = clone $query;
        if (!$grouped && $query->limit === null) {
            // MySQL 5.7 单表别名也需要 DELETE e FROM table AS e。多表语法不支持 ORDER BY。
            $query->joins ??= [];
            return $query->reorder()->delete();
        }

        // Hyperf 联表 DELETE 会丢失 LIMIT，硬删也不保留分组。用原查询锁定主键，在同一条 SQL 内只删主表。
        $from = preg_split('/\s+as\s+/i', (string) $query->from, 2);
        $alias = $from[1] ?? $from[0];
        $key = $alias . '.' . $this->model->getKeyName();
        $picked = $alias . '_delete';
        $query->addSelect("$key as __delete_key")->lockForUpdate();
        return $query->newQuery()->from($query->from)
            ->joinSub($query, $picked, $key, '=', "$picked.__delete_key")
            ->delete();
    }

    /**
     * 把绑定值内插回 SQL 得到"可读完整 SQL"——**仅用于日志/调试展示**。
     * 内插**未做转义**，绝不可把其返回值拿去执行(会造成 SQL 注入)；执行一律用 toSql()+getBindings() 走绑定。
     * @return string
     */
    public function getSql()
    {
        $sql      = $this->toSql();
        $bindings = $this->getBindings();
        if (!Arr::isAssoc($bindings)) {
            foreach ($bindings as $key => $value) {
                $sql = Str::replaceFirst('?', "'{$value}'", $sql);
            }
        }
        return $sql;
    }

    /**
     * Db::raw
     * @param string $fields
     * @return Expression
     */
    public function formatRaw(string $fields)
    {
        $tablePrefix = $this->getModel()
                            ->getPrefix();
        $fields      = preg_replace('/([A-Za-z0-9_]+\.)/', $tablePrefix . '$1', $fields);
        return Db::raw($fields);
    }

    /**
     * 带group的查询统计
     * @return int
     */
    public function groupCount()
    {
        return $this->countGroups($this->toBase());
    }

    private function countGroups(QueryBuilder $builder, array $columns = ['*']): int
    {
        $query = clone $builder;
        $query->columns ??= $columns;
        if (!$query->groups || $query->unions) {
            return $query->getCountForPagination();
        }

        $grammar = $query->getGrammar();
        $groups = preg_split(self::LIST_SEPARATOR, trim($grammar->columnize($query->groups)));
        $fields = preg_split(self::LIST_SEPARATOR, trim($grammar->columnize($query->columns)));
        $fields[0] = preg_replace('/^distinct(?:row)?\b\s*/i', '', $fields[0], 1, $distinct);
        $names = str_replace('`', '', $fields);
        $stars = preg_grep('/^(?:[\w@-]+\.)?\*$/u', $names);
        $keys = str_replace('`', '', $groups);
        $qualified = array_all($keys, static fn ($key) => preg_match('/^[\w@-]+\.\w+$/uD', $key));

        // 只有选列覆盖全部分组键时，去重才不会合并不同的组。
        $wildcard = in_array('*', $stars, true);
        $all = $wildcard || count(array_unique($stars)) > count($query->joins ?? []);
        $covered = $qualified && array_all($keys, static fn ($key) =>
            in_array($key, $names, true) || in_array(Str::before($key, '.') . '.*', $stars, true)
        );
        $query->distinct = ($query->distinct || $distinct) && !$all && !$covered;

        // 联表裸列由 MySQL 按原选列消歧，不推断归属。分组独立于选列时才简化为常量。
        $positional = array_any($groups, static fn ($key) => ctype_digit($key));
        $singleTable = !$query->joins && !$positional && !array_diff($groups, $fields);
        if (!$query->distinct && !$query->havings && ($qualified || $singleTable)) {
            $query->select(new Expression('1'))->setBindings([], 'select');
            return $query->getCountForPagination();
        }

        if (count($fields) > 1 || $wildcard) {
            // 按位置分组必须保留列顺序。原生筛选依赖别名时保留别名，避免改写原生 SQL。
            $rawHaving = array_any($query->havings ?? [], static fn ($item) => !is_string($item['column'] ?? null));
            $dropStars = $stars && !$positional && !$query->distinct
                && ($wildcard || count($stars) > 1 || ($rawHaving && ($qualified || !$query->joins)));
            $fields = $this->uniqueCountColumns($query, $fields, $stars, $groups, $dropStars);
        }
        $query->select(new Expression(implode(', ', $fields)));
        return $query->getCountForPagination();
    }

    // 派生表不允许同名列。只在统计副本上改名，并同步引用该列的 HAVING。
    private function uniqueCountColumns(
        QueryBuilder $query,
        array $fields,
        array $stars,
        array $groups,
        bool $dropStars
    ): array
    {
        $seen = $aliases = [];
        $grammar = $query->getGrammar();
        $having = array_column($query->havings ?? [], 'column');
        $filters = array_map('strtolower', array_filter($having, 'is_string'));
        // 保留表.* 时，单列比较也能跟随显式别名改名。其余原生条件原样保留。
        $simple = [];
        $references = $groups;
        foreach ($query->havings ?? [] as $i => $item) {
            if (is_string($item['column'] ?? null)) {
                continue;
            }
            $sql = (string) ($item['sql'] ?? $item['column']);
            $pattern = isset($item['sql'])
                ? '/^\s*(`\w+`|[a-z_]\w*)(\s*(?:<>|!=|<=|>=|=|<|>)\s*\?)\s*$/iuD'
                : '/^\s*(`\w+`|[a-z_]\w*)\s*$/iuD';
            if ($stars && !$dropStars && preg_match($pattern, $sql, $match)) {
                $name = strtolower(trim($match[1], '`'));
                $filters[] = $name;
                $simple[$i] = [$name, $match[2] ?? ''];
            } else {
                $references[] = $sql;
            }
        }
        $references = strtolower(str_replace('`', '', implode(' ', $references)));
        $referenced = static fn ($name) => preg_match('/(?<![\w.])' . preg_quote($name, '/') . '(?!\w)/u', $references);
        $groupNames = array_map(static fn ($key) => strtolower(trim(Str::afterLast($key, '.'), '`')), $groups);
        foreach ($fields as $i => $field) {
            if (!preg_match('/\s+(as\s+)?(`[^`]+`|\w+)$/iu', $field, $alias)) {
                continue;
            }
            $name = strtolower(trim($alias[2], '`'));
            // 表.* 可能与显式 AS 重名。分组列与别名同名时，HAVING 优先解析分组列。
            if ($stars && !$dropStars && $alias[1] !== '' && !$referenced($name)) {
                $fields[$i] = substr($field, 0, -strlen($alias[2])) . '__count_' . $i;
                if (!in_array($name, $groupNames, true)) {
                    $aliases[$name] = '__count_' . $i;
                }
            } else {
                $seen[$name] = true;
            }
        }
        foreach ($simple as $i => [$name, $comparison]) {
            if (isset($aliases[$name])) {
                $query->havings[$i][$comparison === '' ? 'column' : 'sql'] = $aliases[$name] . $comparison;
            }
        }
        if ($dropStars) {
            $fields = array_diff_key($fields, $stars);
            $stars = [];
            // 只补回结构化 HAVING 引用的普通列，聚合别名已在选列中。
            foreach ($grammar->wrapArray(array_filter($having, 'is_string')) as $column) {
                if (preg_match('/^(?:`[^`]+`\.)?`[^`]+`$/u', (string) $column)
                    && !isset($seen[strtolower(trim($column, '`'))]) && !in_array($column, $fields, true)) {
                    $fields[] = $column;
                }
            }
        }

        // MySQL 对派生列改名可能改变 HAVING 解析。优先保留 joinSub 的原列名，按原下标写回。
        $preferred = [];
        foreach ($query->joins ?? [] as $join) {
            if ($join->table instanceof Expression && $query->havings && !($query->from instanceof Expression)) {
                $table = trim(Str::afterLast((string) $join->table, ' '), '`');
                $preferred += array_filter($fields, static fn ($field) => trim(Str::before($field, '.'), '`') === $table);
            }
        }
        foreach ($preferred + $fields as $i => $field) {
            if (!preg_match('/^(?:(\w+|`[^`]+`)\.)?(\w+|`[^`]+`)$/u', $field, $match)) {
                continue;
            }
            $name = strtolower(trim($match[2], '`'));
            $covered = in_array(trim($match[1], '`') . '.*', $stars, true) || in_array('*', $stars, true);
            $needed = $referenced($name) || in_array($name, $filters, true);
            if (isset($seen[$name]) || $covered || ($stars && !$needed)) {
                $alias = '__count_' . $i;
                $fields[$i] .= ' as ' . $alias;
                if ($match[1] !== '') {
                    $aliases[strtolower(str_replace('`', '', $field))] = $alias;
                }
            }
            $seen[$name] = true;
        }
        // 只同步计数副本中结构化 HAVING 的列名。MySQL 5.7 的派生列也需要此处理。
        foreach ($query->havings ?? [] as $i => $having) {
            if (!is_string($having['column'] ?? null)) {
                continue;
            }
            $column = strtolower(str_replace('`', '', (string) $grammar->wrap($having['column'])));
            if (isset($aliases[$column])) {
                $query->havings[$i]['column'] = $aliases[$column];
            }
        }
        return $fields ?: ['1'];
    }

    // 框架统计时不传选列，联合查询的各分支列数可能因此不一致。
    public function paginate(
        ?int $perPage = null,
        array $columns = ['*'],
        string $pageName = 'page',
        ?int $page = null
    ): LengthAwarePaginatorInterface {
        return $this->query->unions
            ? $this->mypaginate($perPage, $columns, $pageName, $page)
            : parent::paginate($perPage, $columns, $pageName, $page);
    }

    /**
     * 重写 paginate
     * @param int|null $perPage
     * @param array $columns
     * @param string $pageName
     * @param int|null $page
     * @return LengthAwarePaginatorInterface
     */
    private function mypaginate(
        ?int $perPage = null,
        array $columns = ['*'],
        string $pageName = 'page',
        ?int $page = null
    ): LengthAwarePaginatorInterface {
        $page = $page ?: Paginator::resolveCurrentPage($pageName);

        $perPage = $perPage ?: $this->model->getPerPage();
        $builder = $this->toBase();
        //解决group时的count效率问题
        $total   = isset($builder->groups) || $builder->unions ? $this->countGroups($builder, $columns) : $builder->getCountForPagination();
        $results = $total
            ? $this->forPage($page, $perPage)
                   ->get($columns)
            : $this->model->newCollection();

        return $this->paginator(
            $results,
            $total,
            $perPage,
            $page,
            [
                'path'     => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ]
        );
    }

    /**
     * 自定义分页（返回标准的data分页数据）
     * @param array $columns
     * @param int|null $perPage
     * @param int|null $page
     * @return array
     */
    public function pager(array $columns = ['*'], ?int $perPage = null, ?int $page = null)
    {
        $perPage = $perPage ?? rpc_context_get(RpcContextConf::PER_PAGE);
        $perPage = intval($perPage ?? $this->model->getPerPage());
        //页大小须为正:0/负数(含外部传入)回落模型默认页大小(Hyperf 3.2 的 limit() 对负数抛异常)
        if ($perPage <= 0) {
            $perPage = $this->model->getPerPage();
        }
        $this->model->setPerPage($perPage);
        $page = $page ?? rpc_context_get(RpcContextConf::PAGE);
        $page = intval($page ?? 1);

        $paginate = $this->mypaginate($perPage, $columns, 'page', $page);
        $pager    = [
            "perPage"   => $perPage,//每页记录大小
            "currPage"  => $paginate->currentPage(),//当前页
            "itemTotal" => $paginate->total(),//总记录数
            "pageTotal" => $paginate->lastPage(),//总页数
        ];
        $list     = [];
        foreach ($paginate->items() as $item) {
            $list[] = $item->toArray();
        }
        return [
            'list'  => $list,
            'pager' => $pager,
        ];
    }

    /**
     * 全文检索 where。委托框架原生 `whereFullText`(Query\Builder)实现:
     *   - $text 走**参数绑定**(`?` 占位),不再 addslashes 拼接 → 杜绝注入;
     *   - $columns 经 grammar `columnize` 逐列 wrap 转义标识符;
     *   - mode 只取**白名单**映射成原生 $options,非白名单值一律落自然语言模式(不再原样拼接)。
     * 方法名带 Diy 后缀是为避免覆盖父类 Query\Builder 的原生 `whereFullText`。
     *
     * $text 语法(BOOLEAN 模式):无符号=或/自动分词; `+`必须出现; `-`必须不出现; `>`/`<`调权重;
     *   `()`分组; `~`转负相关; `*`后缀通配; `"…"`完全匹配; `@distance`词距。
     *
     * @param string|string[] $columns 检索列
     * @param string          $text    检索词(绑定为参数,安全)
     * @param string|null $mode    检索模式:'BOOLEAN'→布尔模式; 'LANGUAGE'/null→自然语言(默认);
     *                             'LANGUAGE_EX'/'EXPANSION'→自然语言+query expansion; 其它非白名单值→按自然语言处理
     * @return $this
     */
    public function whereFullTextDiy($columns, $text, $mode = null)
    {
        $options = match ($mode) {
            'BOOLEAN'                  => ['mode' => 'boolean'],
            'LANGUAGE_EX', 'EXPANSION' => ['expanded' => true], // MySQL: 自然语言 + WITH QUERY EXPANSION
            default                    => [],                   // 'LANGUAGE'/null/未知 → 自然语言模式
        };

        // 委托父类原生 whereFullText:自动参数绑定 + 列名 wrap + mode 白名单
        $this->whereFullText($columns, (string) $text, $options);
        return $this;
    }

    /**
     * insert or update a record
     *
     * @param array $values
     * @param array $value
     * @return bool
     */
    public function insertOnDuplicate(array $values, array $value)
    {
        $builder = $this->getQuery();   // 查询构造器
        $grammar = $builder->getGrammar();  // 语法器
        // 编译插入语句
        $insert = $grammar->compileInsert($builder, $values);
        // 编译重复后更新列语句。
        $update = $this->compileUpdateColumns($grammar, $value);
        // 构造查询语句
        $query = $insert . ' on duplicate key update ' . $update;
        // 组装sql绑定参数
        $bindings = $this->prepareBindingsForInsertOnDuplicate($grammar, $values, $value);
        // 执行数据库查询
        return $this->getConnection()
                    ->insert($query, $bindings);
    }

    /**
     * Compile all of the columns for an update statement.
     *
     * @param Grammar $grammar
     * @param array $values
     * @return string
     */
    private function compileUpdateColumns(Grammar $grammar, $values)
    {
        return collect($values)
            ->map(
                function ($value, $key) use ($grammar) {
                    return $grammar->wrap($key) . ' = ' . $grammar->parameter($value);
                }
            )
            ->implode(', ');
    }

    /**
     * Prepare the bindings for an insert or update statement.
     *
     * @param Grammar $grammar
     * @param array $values
     * @param array $value
     * @return array
     */
    private function prepareBindingsForInsertOnDuplicate(Grammar $grammar, array $values, array $value)
    {
        // Merge array of bindings
        $bindings = Arr::flatten($values, INF);
        $bindings = array_merge($bindings, array_values($value));
        // Remove all of the expressions from a list of bindings.
        return array_values(
            array_filter(
                $bindings,
                function ($binding) use ($grammar) {
                    return !$grammar->isExpression($binding);
                }
            )
        );
    }
}
