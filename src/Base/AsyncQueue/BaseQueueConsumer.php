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
            if ($timer !== false) {
                \Swoole\Timer::clear($timer);
            }
        }
    }

    protected function reloadChannels($i = null)
    {
        //进程进入停止流程(ProcessManager::setRunning(false))后不再 reload/重排 Timer——
        //与 Driver::consume 的 while(isRunning()) 一致,避免在退出中的进程上空跑 reload 并续命 Timer。
        if (!ProcessManager::isRunning()) {
            return;
        }
        $i = is_null($i) ? $this->reloadCount : $i;

        $handleTimeout = (intval($this->config['handle_timeout'] ?? 60) + 2) * 1000;
        foreach ($this->reloadChannel as $channel) {
            $this->driver->reload($channel);
        }
        $i--;
        if ($i <= 0) {
            return;
        }
        \Swoole\Timer::after(
            $handleTimeout,
            function () use ($i) {
                $this->reloadChannels($i);
            }
        );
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
