<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Base\AsyncQueue;

use Hyperf\AsyncQueue\Driver\DriverInterface;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Process\AbstractProcess;
use Dleno\CommonCore\Tools\Logger;
use Hyperf\Process\ProcessManager;
use Psr\Container\ContainerInterface;

class BaseQueueConsumer extends AbstractProcess
{
    protected float $recvTimeout = 1.0;

    protected string $queue = 'default';

    protected DriverInterface $driver;

    protected array $config;

    protected array $reloadChannel = [];

    protected int $reloadCount = 3;

    // 每次 handle() 独立的恢复状态。协程服务下多个 handle() 会共用本对象。
    private ?\stdClass $recovery = null;

    /**
     * 运行期间是否周期恢复 timeout 通道（默认关闭）。
     * 启动恢复只在启动后跑 $reloadCount 轮；开启后每隔 (handle_timeout + 2) 秒再把 timeout 通道里的任务放回等待队列，
     * 用于长期运行、不常重启的消费进程。只恢复 timeout（不重投已耗尽的 failed），且仅当 $reloadChannel 含 timeout 时生效。
     * 注意：执行时间超过 handle_timeout 的任务会被判超时并在恢复后再执行一次，开启前要确认任务可重入或 handle_timeout 足够长。
     */
    protected bool $timeoutRecovery = false;

    public function __construct(ContainerInterface $container)
    {
        parent::__construct($container);

        $driver = get_inject_obj(BaseDriverFactory::class);
        $queue  = $this->getQueue() ?: 'default';
        if (!$driver->has($queue)) {
            $config = $this->getConfig();
            if (is_array($config) && !empty($config)) {
                $driver->set($queue, $config);
            }
        }

        $this->driver = $driver->get($queue);
        $this->config = $driver->getConfig($queue);

        $this->name = "queue.{$this->queue}";
        $this->nums = $this->config['processes'] ?? 1;
    }

    public function handle(): void
    {
        if (!$this->driver instanceof DriverInterface) {
            $logger = $this->container->get(StdoutLoggerInterface::class);
            $logger->critical(
                sprintf(
                    '[CRITICAL] process %s is not work as expected, please check the config in [%s]',
                    BaseQueueConsumer::class,
                    'config/autoload/async_queue.php'
                )
            );
            return;
        }
        //开始reload机制，处理发布时的中断任务
        $recovery = $this->recovery = (object) ['active' => true, 'timer' => false];
        $this->reloadChannels();

        //运行期周期恢复 timeout 通道：关闭时不创建定时器
        $timer = false;
        if ($this->timeoutRecovery && in_array('timeout', $this->reloadChannel, true)) {
            $interval = (intval($this->config['handle_timeout'] ?? 60) + 2) * 1000;
            $timer    = \Swoole\Timer::tick($interval, function () {
                if (!ProcessManager::isRunning()) {
                    return;
                }
                try {
                    $this->driver->reload('timeout');
                } catch (\Throwable $error) {
                    Logger::businessLog('QueueRecovery')->warning(
                        'Timeout recovery failed',
                        ['queue' => $this->queue, 'error' => $error->getMessage()]
                    );
                }
            });
        }
        try {
            $this->driver->consume();
        } finally {
            $recovery->active = false;
            if ($recovery->timer !== false) {
                \Swoole\Timer::clear($recovery->timer);
            }
            if ($timer !== false) {
                \Swoole\Timer::clear($timer);
            }
        }
    }

    protected function reloadChannels($i = null)
    {
        // 子类可能重写 handle() 后直接调用本方法。
        $this->recovery ??= (object) ['active' => true, 'timer' => false];
        $this->reloadRound($this->reloadChannel, $i ?? $this->reloadCount, $this->recovery, $i === null);
    }

    private function reloadRound(array $channels, int $remaining, \stdClass $recovery, bool $first = false): void
    {
        $failed = [];
        foreach ($channels as $channel) {
            // reload 等待期间消费可能已经结束。
            if (!$recovery->active || !ProcessManager::isRunning()) {
                return;
            }
            try {
                $this->driver->reload($channel);
            } catch (\Throwable $error) {
                if ($first) {
                    // 尚未开始消费，启动失败仍由框架重启。
                    throw $error;
                }
                $failed[] = $channel;
                Logger::stdoutLog()->warning(
                    sprintf('Queue recovery failed [%s/%s]: %s', $this->queue, $channel, $error->getMessage())
                );
            }
        }
        // 原定轮次用完后，只补本轮失败的通道，避免重复恢复已成功的 failed 队列。
        if (--$remaining <= 0) {
            $channels = $failed;
            $remaining = 1;
        }
        if (!$channels || !$recovery->active || !ProcessManager::isRunning()) {
            return;
        }
        $interval = (intval($this->config['handle_timeout'] ?? 60) + 2) * 1000;
        $recovery->timer = \Swoole\Timer::after($interval, function () use ($channels, $remaining, $recovery) {
            $recovery->timer = false;
            $this->reloadRound($channels, $remaining, $recovery);
        });
    }

    /**
     * 获取要使用的队列
     * @return string
     */
    public function getQueue()
    {
        return $this->queue;
    }

    /**
     * 自定义 async_queue 对应的$this->queue配置项（动态queue时才需要处理此函数）
     * @return array
     */
    public function getConfig()
    {
        return [];
    }

    protected function _getConfig($name = 'default')
    {
        $config = get_inject_obj(ConfigInterface::class)->get('async_queue.' . $name, []);
        if (!empty($config)) {
            //独立队列
            $config['channel'] = $this->getQueue();
        }
        return $config;
    }
}
