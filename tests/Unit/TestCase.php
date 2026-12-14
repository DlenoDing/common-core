<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Contract\ConfigInterface;
use Hyperf\HttpMessage\Server\Request as ServerRequest;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    private array $configBackup = [];

    protected function setConfig(string $key, mixed $value): void
    {
        $config = ApplicationContext::getContainer()->get(ConfigInterface::class);
        if (!array_key_exists($key, $this->configBackup)) {
            $this->configBackup[$key] = $config->has($key) ? [$config->get($key)] : null;
        }
        $config->set($key, $value);
    }

    protected function tearDown(): void
    {
        $config = ApplicationContext::getContainer()->get(ConfigInterface::class);
        foreach (array_reverse($this->configBackup, true) as $key => $old) {
            if ($old !== null) {
                $config->set($key, $old[0]);
                continue;
            }
            //原来没有这个键：从上一级数组里删掉，而不是写成 null（config() 读到 null 不会再用默认值）
            $pos = strrpos($key, '.');
            if ($pos === false) {
                $config->set($key, null);
                continue;
            }
            $parent = $config->get(substr($key, 0, $pos));
            if (is_array($parent)) {
                unset($parent[substr($key, $pos + 1)]);
                $config->set(substr($key, 0, $pos), $parent);
            }
        }
        $this->configBackup = [];
        Context::destroy(ServerRequestInterface::class);
        Context::destroy(ResponseInterface::class);
        parent::tearDown();
    }

    protected function makeRequest(string $method = 'POST', string $body = '', array $headers = []): ServerRequestInterface
    {
        $request = (new ServerRequest($method, 'http://localhost/api/test', $headers))->withBody(new SwooleStream($body));
        Context::set(ServerRequestInterface::class, $request);
        return $request;
    }
}
