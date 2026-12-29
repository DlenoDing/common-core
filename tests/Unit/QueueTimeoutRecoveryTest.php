<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Base\AsyncQueue\BaseQueueConsumer;
use Hyperf\AsyncQueue\Driver\DriverInterface;
use Hyperf\Process\ProcessManager;

class QueueTimeoutRecoveryTest extends TestCase
{
    private function consumer(DriverInterface $driver, bool $recovery): BaseQueueConsumer
    {
        return new class($driver, $recovery) extends BaseQueueConsumer {
            public function __construct(DriverInterface $driver, bool $recovery)
            {
                $this->driver          = $driver;
                $this->config          = ['handle_timeout' => 0]; //仅本用例缩短间隔（0+2 秒）
                $this->reloadChannel   = ['timeout', 'failed'];
                $this->timeoutRecovery = $recovery;
            }

            protected function reloadChannels($i = null)
            {
                //启动恢复只跑一轮，便于计数
                foreach ($this->reloadChannel as $channel) {
                    $this->driver->reload($channel);
                }
            }
        };
    }

    private function runConsumer(DriverInterface $driver, bool $recovery): void
    {
        $running = ProcessManager::isRunning();
        ProcessManager::setRunning(true);
        try {
            $this->consumer($driver, $recovery)->handle();
        } finally {
            ProcessManager::setRunning($running);
            \Mockery::close();
        }
    }

    public function testRecoveryIsOffByDefaultAndCreatesNoTimer(): void
    {
        $this->assertFalse((new \ReflectionProperty(BaseQueueConsumer::class, 'timeoutRecovery'))->getDefaultValue());
        $driver = \Mockery::mock(DriverInterface::class);
        $before = iterator_to_array(\Swoole\Timer::list());
        $driver->shouldReceive('reload')->with('timeout')->once();
        $driver->shouldReceive('reload')->with('failed')->once();
        $driver->shouldReceive('consume')->once()->andReturnUsing(function () use ($before) {
            self::assertSame([], array_values(array_diff(iterator_to_array(\Swoole\Timer::list()), $before)));
            \Swoole\Coroutine::sleep(2.1);
        });
        $this->runConsumer($driver, false);
    }

    public function testLastRoundOnlyRetriesFailedChannels(): void
    {
        $driver = \Mockery::mock(DriverInterface::class);
        $calls = [];
        $driver->shouldReceive('reload')->andReturnUsing(static function ($channel) use (&$calls) {
            $calls[] = $channel;
            if (count($calls) === 3) {
                throw new \RuntimeException('timeout channel unavailable');
            }
            return 0;
        });
        $driver->shouldReceive('consume')->once()->andReturnUsing(static function () {
            \Swoole\Coroutine::sleep(4.3);
        });
        $consumer = new class($driver) extends BaseQueueConsumer {
            public function __construct(DriverInterface $driver)
            {
                $this->driver = $driver;
                $this->config = ['handle_timeout' => 0];
                $this->reloadCount = 2;
                $this->reloadChannel = ['timeout', 'failed'];
            }
        };
        $running = ProcessManager::isRunning();
        ProcessManager::setRunning(true);
        try {
            $consumer->handle();
            self::assertSame(['timeout', 'failed', 'timeout', 'failed', 'timeout'], $calls);
        } finally {
            ProcessManager::setRunning($running);
            \Mockery::close();
        }
    }

    public function testEnabledRecoveryReloadsOnlyTimeoutAndClearsItsTimer(): void
    {
        $driver = \Mockery::mock(DriverInterface::class);
        $before = iterator_to_array(\Swoole\Timer::list());
        $timer  = null;
        $driver->shouldReceive('reload')->with('timeout')->twice(); //启动一次、运行期间一次
        $driver->shouldReceive('reload')->with('failed')->once();   //failed 只在启动时恢复
        $driver->shouldReceive('consume')->once()->andReturnUsing(function () use ($before, &$timer) {
            $created = array_values(array_diff(iterator_to_array(\Swoole\Timer::list()), $before));
            self::assertCount(1, $created);
            $timer = $created[0];
            \Swoole\Coroutine::sleep(2.1);
        });
        $this->runConsumer($driver, true);
        $this->assertFalse(\Swoole\Timer::exists($timer), '消费结束后必须清掉自己的定时器');
    }
}
