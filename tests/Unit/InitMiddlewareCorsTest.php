<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Middleware\Http\InitMiddleware;
use Hyperf\Context\Context;
use Hyperf\HttpMessage\Server\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class InitMiddlewareCorsTest extends TestCase
{
    private function cors(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $m = new class extends InitMiddleware {
            public function cors(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
            {
                return $this->applyCorsHeaders($request, $response);
            }
        };
        return $m->cors($request, $response);
    }

    public function testReflectModeKeepsExistingBehaviour(): void
    {
        $this->setConfig('cors.allow_headers', ['Content-Type', 'Client-AppKey']);
        //未配置 cors.allow_methods：路由表不可用时回退 default_allow_methods
        $this->setConfig('app.default_allow_methods', ['POST', 'GET']);
        $request  = $this->makeRequest('POST', '', ['Origin' => 'https://a.example.com']);
        $response = $this->cors($request, new Response());
        $this->assertSame([
            'access-control-max-age'           => ['3600'],
            'access-control-allow-methods'     => ['POST,GET'],
            'access-control-allow-headers'     => ['Content-Type,Client-AppKey'],
            'access-control-allow-origin'      => ['https://a.example.com'],
            'access-control-allow-credentials' => ['true'],
            'vary'                             => ['Origin'],
        ], array_change_key_case($response->getHeaders()));

        //没有 Origin 时不输出来源相关的头
        $response = $this->cors($this->makeRequest(), new Response());
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
        $this->assertFalse($response->hasHeader('Vary'));
    }

    public function testStaticModeWritesFixedHeadersInOrderWithoutOrigin(): void
    {
        $this->setConfig('cors', ['mode' => 'static', 'allow_origin' => '*', 'allow_credentials' => true]);
        $this->setConfig('cors.allow_methods', ['POST', 'GET', 'HEAD']);
        $this->setConfig('cors.allow_headers', ['Content-Type', 'Client-AppKey']);
        $existing = (new Response())
            ->withHeader('Server', 'pay')
            ->withHeader('Vary', 'Accept')
            ->withHeader('Access-Control-Allow-Origin', 'https://old.example.com');
        $response = $this->cors($this->makeRequest(), $existing);
        $this->assertSame([
            'server'                           => ['pay'],
            'access-control-allow-credentials' => ['true'],
            'access-control-max-age'           => ['3600'],
            'access-control-allow-origin'      => ['*'],
            'access-control-allow-methods'     => ['POST,GET,HEAD'],
            'access-control-allow-headers'     => ['Content-Type,Client-AppKey'],
        ], array_change_key_case($response->getHeaders()));
    }

    public function testOnlyCorsKeysAreRead(): void
    {
        //旧的 app.ac_allow_* 不再读取
        $this->setConfig('app.ac_allow_headers', ['Content-Type', 'Client-Old']);
        $this->setConfig('app.ac_allow_methods', ['POST']);
        $this->setConfig('app.ac_allow_origins', ['https://old.example.com']);
        $this->setConfig('app.default_allow_methods', ['POST', 'GET']);
        $response = $this->cors($this->makeRequest('POST', '', ['Origin' => 'https://new.example.com']), new Response());
        $this->assertSame('Content-Type', $response->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertSame('POST,GET', $response->getHeaderLine('Access-Control-Allow-Methods'));
        $this->assertSame('https://new.example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));

        //cors.* 生效
        $this->setConfig('cors', [
            'allow_headers' => ['Content-Type', 'Client-New'],
            'allow_methods' => ['GET', 'POST'],
            'allow_origins' => ['https://new.example.com'],
        ]);
        $response = $this->cors($this->makeRequest('POST', '', ['Origin' => 'https://new.example.com']), new Response());
        $this->assertSame('Content-Type,Client-New', $response->getHeaderLine('Access-Control-Allow-Headers'));
        $this->assertSame('GET,POST', $response->getHeaderLine('Access-Control-Allow-Methods'));
        $this->assertSame('https://new.example.com', $response->getHeaderLine('Access-Control-Allow-Origin'));

        //都没配置：只有 Content-Type
        $this->setConfig('cors', []);
        $this->assertSame('Content-Type', $this->cors($this->makeRequest(), new Response())->getHeaderLine('Access-Control-Allow-Headers'));
    }

    public function testOptionsStatusAndContextAreConfigurable(): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new \LogicException('OPTIONS must not reach the handler');
            }
        };
        Context::set(ResponseInterface::class, new Response());
        $response = (new InitMiddleware())->process($this->makeRequest('OPTIONS'), $handler);
        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(200, Context::get(ResponseInterface::class)->getStatusCode());

        $this->setConfig('cors', ['options_status' => 200, 'options_update_context' => true]);
        Context::set(ResponseInterface::class, new Response());
        $response = (new InitMiddleware())->process($this->makeRequest('OPTIONS'), $handler);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($response, Context::get(ResponseInterface::class));
    }
}
