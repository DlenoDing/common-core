<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Model;

use Hyperf\Database\Query\Builder;
use Hyperf\Database\Query\Grammars\MySqlGrammar;
use Hyperf\Database\Query\JoinClause;

/** @internal 日期分表按 ID 未唯一命中时，整组 WHERE 必须为假，包括后续追加的 OR。 */
final class MissingShardGrammar extends MySqlGrammar
{
    protected function compileWheres(Builder $query): string
    {
        $where = parent::compileWheres($query);
        if ($query instanceof JoinClause) {
            return $where;
        }
        return $where === '' ? 'where 0 = 1' : 'where 0 = 1 and (' . substr($where, strlen('where ')) . ')';
    }
}
