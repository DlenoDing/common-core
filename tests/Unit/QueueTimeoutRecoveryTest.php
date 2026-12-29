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

    public function testRunningRecoveryStopsAfterConsumptionEnds(): void
    {
        $driver = \Mockery::mock(DriverInterface::class);
        $before = iterator_to_array(\Swoole\Timer::list());
        $calls = [];
        $entered = new \Swoole\Coroutine\Channel(1);
        $resume = new \Swoole\Coroutine\Channel(1);
        $driver->shouldReceive('reload')->andReturnUsing(static function ($channel) use (&$calls, $entered, $resume) {
            $calls[] = $channel;
            if (count($calls) === 3) {
                $entered->push(true);
                $resume->pop(5);
            }
            return 0;
        });
        // 第二轮恢复停在第一个通道时，消费正常结束。
        $driver->shouldReceive('consume')->once()->andReturnUsing(static fn () => $entered->pop(5));
        $this->withRunning(function () use ($driver, $before, $resume, &$calls) {
            $this->roundsConsumer($driver, 3)->handle();
            $resume->push(true);
            \Swoole\Coroutine::sleep(0.05);
            self::assertSame(['timeout', 'failed', 'timeout'], $calls);
            self::assertSame([], array_values(array_diff(iterator_to_array(\Swoole\Timer::list()), $before)));
        });
    }

    public function testSharedConsumerKeepsRecoveryOfOtherHandle(): void
    {
        $driver = \Mockery::mock(DriverInterface::class);
        $known = iterator_to_array(\Swoole\Timer::list());
        $timers = [];
        $ready = new \Swoole\Coroutine\Channel(1);
        $ended = new \Swoole\Coroutine\Channel(1);
        $driver->shouldReceive('reload')->andReturn(0);
        $driver->shouldReceive('consume')->twice()->andReturnUsing(static function () use (&$known, &$timers, $ready, $ended) {
            $created = array_values(array_diff(iterator_to_array(\Swoole\Timer::list()), $known));
            self::assertCount(1, $created);
            $known[] = $timers[] = $created[0];
            if (count($timers) === 1) {
                self::assertTrue($ready->pop(1));
                return;
            }
            $ready->push(true);
            self::assertTrue($ended->pop(1));
            self::assertFalse(\Swoole\Timer::exists($timers[0]), '先结束的必须清掉自己的定时器');
            self::assertTrue(\Swoole\Timer::exists($timers[1]), '不能清掉另一个消费者的定时器');
        });
        $this->withRunning(function () use ($driver, &$timers, $ended) {
            $consumer = $this->roundsConsumer($driver, 2);
            \Hyperf\Coroutine\parallel([
                function () use ($consumer, $ended) {
                    $consumer->handle();
                    $ended->push(true);
                },
                fn () => $consumer->handle(),
            ]);
            self::assertFalse(\Swoole\Timer::exists($timers[1]));
        });
    }

    public function testReloadChannelsWorksWithoutParentHandle(): void
    {
        $driver = \Mockery::mock(DriverInterface::class);
        $driver->shouldReceive('reload')->twice()->andReturn(0);
        $this->withRunning(function () use ($driver) {
            (new \ReflectionMethod(BaseQueueConsumer::class, 'reloadChannels'))->invoke($this->roundsConsumer($driver, 1));
            $this->addToAssertionCount(1);
        });
    }

    private function roundsConsumer(DriverInterface $driver, int $rounds): BaseQueueConsumer
    {
        return new class($driver, $rounds) extends BaseQueueConsumer {
            public function __construct(DriverInterface $driver, int $rounds)
            {
                $this->driver = $driver;
                $this->config = ['handle_timeout' => 0];
                $this->reloadCount = $rounds;
                $this->reloadChannel = ['timeout', 'failed'];
            }
        };
    }

    private function withRunning(\Closure $work): void
    {
        $running = ProcessManager::isRunning();
        ProcessManager::setRunning(true);
        try {
            $work();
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
