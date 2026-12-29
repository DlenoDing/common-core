<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Model;

use Closure;
use Hyperf\Database\ConnectionInterface;
use Hyperf\Database\Connectors\ConnectionFactory;

/** @internal 分表建表共用独立写连接，避免 DDL 提交外层业务事务。 */
final class SplitTable
{
    public static function locked(ConnectionInterface $db, string $base, Closure $work): mixed
    {
        $config = $db->getConfig();
        $config['options'][\PDO::ATTR_PERSISTENT] = false;
        $ddl = get_inject_obj(ConnectionFactory::class)->make($config);
        try {
            $lock = hash('sha256', $ddl->getDatabaseName() . '.' . $base);
            $row = (array) $ddl->selectOne('SELECT GET_LOCK(?, 10) AS acquired', [$lock], false);
            if ((int) $row['acquired'] !== 1) {
                throw new \RuntimeException('Cannot acquire split table lock for ' . $base);
            }
            return $work($ddl);
        } finally {
            // 非持久连接断开时 MySQL 一并释放 GET_LOCK。
            $ddl->disconnect();
        }
    }

    public static function create(ConnectionInterface $ddl, string $base, string $physical, int $next): void
    {
        $row = (array) $ddl->selectOne("SHOW CREATE TABLE `$base`", [], false);
        $sql = preg_replace('/^CREATE TABLE `[^`]+`/', "CREATE TABLE IF NOT EXISTS `$physical`", $row['Create Table'], 1);
        $sql = preg_replace('/(\n\) ENGINE=\S+) AUTO_INCREMENT=\d+/i', '$1', $sql, 1);
        $ddl->statement($sql . ($next > 1 ? ' AUTO_INCREMENT=' . $next : ''));
    }
}
