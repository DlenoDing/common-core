<?php

declare(strict_types=1);

use Dleno\CommonCore\Conf\RequestConf;
use Dleno\CommonCore\Tools\Output\ErrorOutLog;
use Dleno\DingTalk\Robot;
use Hyperf\Context\Context;
use Hyperf\Coroutine\Coroutine;

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/../../src/class_map/Hyperf/Coroutine/Coroutine.php';

class RecordingRobot extends Robot
{
    public int $sent = 0;
    public function __construct() {}

    public function exception(Throwable $e, $data = [], $at = [], bool $wait = false, array $hide = [])
    {
        ++$this->sent;
        return true;
    }
}

Swoole\Coroutine\run(function () use ($config) {
    Context::set('private', 1);
    Context::set(RequestConf::REQUEST_TRACE_ID, 'trace');
    foreach ([[null, ['trace', null]], [[], [null, null]], [['private'], [null, 1]]] as [$keys, $expected]) {
        $config->set('app.global_context', $keys);
        $result = new Swoole\Coroutine\Channel(1);
        Coroutine::create(fn () => $result->push([Context::get(RequestConf::REQUEST_TRACE_ID), Context::get('private')]));
        check($result->pop(1) === $expected, 'context propagation');
    }

    $default = new RecordingRobot();
    $trace = new RecordingRobot();
    (new ReflectionProperty(Robot::class, 'robots'))->setValue(null, compact('default', 'trace'));
    $config->set('dingtalk.configs', ['default' => ['enable' => true], 'trace' => ['enable' => true]]);
    ErrorOutLog::writeLog(new RuntimeException('default'));
    foreach (['', null, false, 'missing', 'trace'] as $group) {
        $config->set('dingtalk.trace', $group);
        ErrorOutLog::writeLog(new RuntimeException('fixture'));
    }
    check($default->sent === 1 && $trace->sent === 1, 'unexpected notification target');
    echo "coroutine context and notification routing OK\n";
});
