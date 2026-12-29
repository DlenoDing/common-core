<?php

declare(strict_types=1);

use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Database\ConnectionResolverInterface;
use Hyperf\DbConnection\ConnectionResolver;
use Psr\EventDispatcher\EventDispatcherInterface;

require __DIR__ . '/../Unit/bootstrap.php';

function check(bool $ok, string $what): void
{
    if (!$ok) {
        throw new RuntimeException($what);
    }
}

function rejected(Closure $action): void
{
    try {
        $action();
    } catch (LogicException) {
        return;
    }
    throw new RuntimeException('Expected unsupported operation to be rejected');
}

check(getenv('ISOLATED_TEST') === '1', 'Run with tests/integration/run.py');
Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
$config = $container->get(ConfigInterface::class);
$config->set('databases.tenant', [
    'driver' => 'mysql', 'host' => 'mysql', 'database' => 'test', 'username' => 'root',
    'password' => 'isolated-test-only', 'prefix' => 'p_', 'pool' => ['max_connections' => 12],
]);
$config->set('redis.default', ['host' => 'redis', 'port' => 6379, 'db' => 0]);
$config->set('amqp.default', [
    'host' => 'mqreview', 'user' => 'review', 'password' => 'isolated-test-only',
    'pool' => ['connections' => 1],
]);
$config->set('amqp.offline', ['host' => '127.0.0.1', 'port' => 1] + $config->get('amqp.default'));
$container->define(Hyperf\Contract\LengthAwarePaginatorInterface::class, Hyperf\Paginator\LengthAwarePaginator::class);
$container->set(ConnectionResolverInterface::class, new ConnectionResolver($container));
$container->set(EventDispatcherInterface::class, new class implements EventDispatcherInterface {
    public int $failures = 0;
    public function dispatch(object $event): object
    {
        if ($event instanceof Hyperf\Amqp\Event\FailToConsume) {
            ++$this->failures;
        }
        return $event;
    }
});
$config->set(StdoutLoggerInterface::class, ['log_level' => ['warning', 'error']]);
$container->set(StdoutLoggerInterface::class, new Hyperf\Framework\Logger\StdoutLogger($config));
