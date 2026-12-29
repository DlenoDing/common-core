<?php

declare(strict_types=1);

use Dleno\CommonCore\Base\AsyncQueue\BaseQueueConsumer;
use Dleno\CommonCore\Base\AsyncQueue\RedisDriver;
use Hyperf\Context\ApplicationContext;
use Hyperf\Process\ProcessManager;

require __DIR__ . '/bootstrap.php';

class RecoveryJob extends Hyperf\AsyncQueue\Job
{
    public function handle()
    {
        echo "job-start\n";
        Swoole\Coroutine::sleep(5.3);
        echo "job-done\n";
    }
}

class RecoveryDriver extends RedisDriver
{
    private int $successfulRounds = 0;
    public function reload(?string $queue = null): int
    {
        echo "reload $queue\n";
        try {
            $count = parent::reload($queue);
        } catch (Throwable $error) {
            if ($queue === 'failed') {
                touch('/tmp/reload-failed');
            }
            throw $error;
        }
        if ($queue === 'failed' && ++$this->successfulRounds === 2) {
            ProcessManager::setRunning(false);
            echo "third-round-restored\n";
        }
        return $count;
    }

    public function ack(mixed $data): bool
    {
        $result = parent::ack($data);
        check($result, 'ACK failed');
        echo "job-ack\n";
        return $result;
    }
}
class RecoveryConsumer extends BaseQueueConsumer
{
    protected array $reloadChannel = ['timeout', 'failed'];
    // 第二轮恰好 Redis 断开，检验末轮失败也能补回。
    protected int $reloadCount = 2;
    public function __construct()
    {
        $this->config = ['channel' => '{recovery}', 'handle_timeout' => 6, 'timeout' => 1];
        $this->driver = new RecoveryDriver(ApplicationContext::getContainer(), $this->config);
    }
    public function prepare(): void
    {
        check($this->driver->push(new RecoveryJob(), 5), 'enqueue');
    }
}

ProcessManager::setRunning(true);
Swoole\Coroutine\run(function () use ($argv) {
    $consumer = new RecoveryConsumer();
    if ($argv[1] === 'startup') {
        try {
            $consumer->handle();
        } catch (Throwable $error) {
            check(str_contains(strtolower($error->getMessage()), 'refused'), 'unexpected startup failure');
            echo "first reload failed before consume\n";
            return;
        }
        throw new RuntimeException('startup error swallowed');
    }
    $consumer->prepare();
    $consumer->handle();
});
