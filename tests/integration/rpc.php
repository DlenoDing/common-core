<?php

declare(strict_types=1);

use Dleno\CommonCore\Base\Amqp\BaseConsumer;
use Dleno\CommonCore\Base\Amqp\BaseProducer;
use Dleno\CommonCore\Base\Amqp\ConnectionFactory;
use Dleno\CommonCore\Base\Amqp\Consumer;
use Dleno\CommonCore\Conf\RequestConf;
use Dleno\CommonCore\JsonRpc\RpcMqCall;
use Hyperf\Amqp\Message\ProducerMessageInterface;
use Hyperf\Amqp\Producer;
use Hyperf\Amqp\Result;
use Hyperf\Context\Context;
use Hyperf\Contract\StdoutLoggerInterface;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;
use Psr\EventDispatcher\EventDispatcherInterface;

require __DIR__ . '/bootstrap.php';

class RetryMessage extends BaseProducer
{
    public static string $queue;
    public function __construct($data, $delay = 0)
    {
        parent::__construct($data);
        $this->setExchange('retry')->setRoutingKey(self::$queue);
        if (str_ends_with(self::$queue, 'offline')) {
            $this->setPoolName('offline');
        }
    }
    public function serialize(): string
    {
        if (self::$queue === 'interrupt') {
            Swoole\Timer::after(700, static fn () => posix_kill(getmypid(), SIGKILL));
        }
        if (self::$queue === 'invalid') {
            throw new RuntimeException('bad payload');
        }
        return parent::serialize();
    }
}
class RetryConsumer extends BaseConsumer
{
    public int $calls = 0;
    public function fail(array $body): void
    {
        ++$this->calls;
        throw new RuntimeException('synthetic business failure');
    }
    public function consume($data): Result
    {
        Context::set(RequestConf::REQUEST_NO_LOG, true);
        Context::set(RequestConf::REQUEST_TRACE_ID, 'synthetic');
        $this->requeue = !str_starts_with($this->getQueue(), 'disabled-');
        RpcMqCall::consumerRpc([$this, 'fail'], $data, RetryMessage::class, $this->getQueue() === 'interrupt' ? 5 : 0.1);
        return Result::ACK;
    }
}

Swoole\Coroutine\run(function () use ($container, $argv) {
    $container->set(Hyperf\Amqp\Packer\Packer::class, new Hyperf\Codec\Packer\JsonPacker());
    $factory = new ConnectionFactory($container);
    $container->set(Hyperf\Amqp\ConnectionFactory::class, $factory);
    $consumer = new Consumer($container, $factory, $container->get(StdoutLoggerInterface::class));
    $events = $container->get(EventDispatcherInterface::class);
    $conn = $factory->getConnection('default');
    $ch = $conn->getChannel();
    $ch->exchange_declare('retry', 'direct', false, true, false);
    $queue = RetryMessage::$queue = $argv[1];
    $body = ['data' => ['example'], 'number' => 1, 'retry' => 2];
    if ($queue === 'redelivered') {
        $msg = $ch->basic_get('interrupt', true);
        check($msg && $msg->isRedelivered() && json_decode($msg->getBody(), true) === $body, 'lost original');
        check(!$ch->basic_get('interrupt', true), 'extra message');
    } else {
        $ch->queue_declare("$queue.dead", false, true, false, false);
        $args = new AMQPTable(['x-dead-letter-exchange' => '', 'x-dead-letter-routing-key' => "$queue.dead"]);
        $ch->queue_declare($queue, false, true, false, false, false, $args);
        $ch->queue_bind($queue, 'retry', $queue);
        if (in_array(str_replace('disabled-', '', $queue), ['negative', 'exception', 'timeout'])) {
            // 只替换发布确认结果。原消息、拒绝、回队、DLX 仍走真实 broker。
            $container->set(Producer::class, new class($container, $factory) extends Producer {
                public function produce(ProducerMessageInterface $producerMessage, bool $confirm = false, int $timeout = 5): bool
                {
                    check($confirm, 'confirm flag');
                    if (str_ends_with(RetryMessage::$queue, 'exception')) {
                        throw new RuntimeException('synthetic send error');
                    }
                    if (str_ends_with(RetryMessage::$queue, 'timeout')) {
                        throw new PhpAmqpLib\Exception\AMQPTimeoutException('synthetic confirm timeout');
                    }
                    return false;
                }
            });
        }
        $ch->basic_publish(new AMQPMessage(json_encode($body)), 'retry', $queue);
        $message = (new RetryConsumer())->setQueue($queue);
        $deadLetter = function () use ($ch, $queue) {
            for ($i = 0; $i < 50; ++$i) {
                if ($dead = $ch->basic_get("$queue.dead", true)) {
                    return json_decode($dead->getBody(), true);
                }
                Swoole\Coroutine::sleep(.02);
            }
            return null;
        };
        $dispatch = function ($msg) use ($consumer, $message) {
            $cb = (new ReflectionMethod($consumer, 'getCallback'))->invoke($consumer, $message, $msg);
            $cb();
        };
        $dispatch($ch->basic_get($queue, false));
        check($message->calls === 1, 'business callback count');
        $retry = $ch->basic_get($queue, false);
        if (in_array($queue, ['negative', 'exception', 'timeout', 'offline'])) {
            check($retry && $retry->isRedelivered() && json_decode($retry->getBody(), true) === $body, 'expected original');
            $retry->ack();
            check($events->failures === 0 && !$ch->basic_get("$queue.dead", true), 'unexpected DROP');
        } else {
            check($events->failures === 1 && $deadLetter() === $body, 'lost FailToConsume or DLX');
            if ($queue === 'confirmed') {
                $body['number'] = 2;
                check($retry && json_decode($retry->getBody(), true) === $body, 'retry body');
                $dispatch($retry);
                check($message->calls === 2 && $events->failures === 2 && $deadLetter() === $body, 'exhaustion');
            } else {
                check(!$retry, 'requeued invalid or disabled');
            }
        }
        check(!$ch->basic_get($queue, true), 'extra retry');
    }
    echo "RPC $queue OK\n";
    Hyperf\Coordinator\CoordinatorManager::until(Hyperf\Coordinator\Constants::WORKER_EXIT)->resume();
});
