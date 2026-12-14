<?php

declare(strict_types=1);

//单元测试引导：最小容器 + 可改写的配置，不连数据库、Redis、MQ。
! defined('BASE_PATH') && define('BASE_PATH', __DIR__);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Hyperf\Config\Config;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\Di\Container;
use Hyperf\Di\Definition\DefinitionSource;
use Hyperf\HttpServer\Contract\RequestInterface;
use Hyperf\HttpServer\Request;

$container = new Container(new DefinitionSource([
    ConfigInterface::class  => static fn () => new Config([
        'app_env' => 'test',
        //日志写进内存丢弃，不落文件
        'logger'  => array_fill_keys(['default', 'api', 'sql', 'business'], [
            'handler'   => ['class' => Monolog\Handler\NullHandler::class, 'constructor' => []],
            'formatter' => ['class' => Monolog\Formatter\LineFormatter::class, 'constructor' => []],
        ]),
    ]),
    RequestInterface::class => Request::class,
    StdoutLoggerInterface::class => static fn () => new class extends Psr\Log\AbstractLogger implements StdoutLoggerInterface {
        public function log($level, string|Stringable $message, array $context = []): void
        {
        }
    },
]));
//测试里故意让 TLS 握手失败，不输出 Swoole 的 NOTICE
Swoole\Coroutine::set(['log_level' => SWOOLE_LOG_WARNING]);
ApplicationContext::setContainer($container);
