<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Tools\Http\ElasticHttpPool;
use Dleno\CommonCore\Tools\Http\HttpClient;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Server;
use Swoole\Coroutine\Socket;
use Swoole\Runtime;

/** 传输参数 client=curl、http_version */
class HttpClientCurlTest extends TestCase
{
    private const CURL = ['client' => 'curl'];

    private int $flags = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->flags = Runtime::getHookFlags();
        Runtime::setHookFlags(SWOOLE_HOOK_ALL);
    }

    protected function tearDown(): void
    {
        Runtime::setHookFlags($this->flags);
        parent::tearDown();
    }

    /** 起 HTTP 服务并执行 $run($port)，返回服务端收到的请求 [['协议', '方法', '正文', 请求头], ...] */
    private function serve(callable $handler, callable $run, bool $tls = false, string $ip = '127.0.0.1'): array
    {
        $seen   = [];
        $server = new Server($ip, 0, $tls);
        if ($tls) {
            [$cert, $key] = $this->certificate();
            $server->set(['ssl_cert_file' => $cert, 'ssl_key_file' => $key, 'open_http2_protocol' => true]);
        }
        $server->handle('/', function ($request, $response) use (&$seen, $handler) {
            $seen[] = [$request->server['server_protocol'], $request->server['request_method'], (string) $request->getContent(), $request->header];
            $handler($request, $response);
        });
        Coroutine::create(static fn () => $server->start());
        Coroutine::sleep(0.05);
        try {
            $run($server->port);
        } finally {
            $server->shutdown();
        }
        return $seen;
    }

    /** 收完整个请求后按 $reply 应答并立即断开；返回收到的请求数 */
    private function rawServe(string $reply, callable $run): int
    {
        $count  = 0;
        $server = new Socket(AF_INET, SOCK_STREAM, 0);
        $server->bind('127.0.0.1', 0);
        $server->listen(16);
        Coroutine::create(static function () use ($server, $reply, &$count) {
            while ($conn = $server->accept(5)) {
                //读到完整正文（Content-Length）才算收到一次
                $data = '';
                while (!preg_match('/content-length: (\d+)/i', $data, $m) || strlen((string) strstr($data, "\r\n\r\n")) < 4 + (int) $m[1]) {
                    if (!is_string($part = $conn->recv(65536, 1)) || $part === '') {
                        break;
                    }
                    $data .= $part;
                }
                if (str_ends_with($data, "\r\n\r\np")) {
                    ++$count;
                    $reply !== '' && $conn->sendAll($reply);
                }
                $conn->close();
            }
        });
        try {
            $run($server->getsockname()['port']);
            Coroutine::sleep(0.3);
        } finally {
            $server->close();
        }
        return $count;
    }

    private function certificate(): array
    {
        $dir  = sys_get_temp_dir();
        $key  = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
        openssl_x509_export_to_file($cert, $dir . '/curl-test.crt');
        openssl_pkey_export_to_file($key, $dir . '/curl-test.key');
        return [$dir . '/curl-test.crt', $dir . '/curl-test.key'];
    }

    public function testQueryAndFormBytesAcrossClients(): void
    {
        $form = 'application/x-www-form-urlencoded';
        $json = 'application/json; charset=utf-8';
        $text = new class implements \Stringable {
            public string $public = 'ok';
            private string $private = 'local';
            public function __toString(): string { return '{"x":1}'; }
        };
        $expected = [];
        $received = [];
        $this->setConfig('http_client.driver_pool', ['min_connections' => 0]);
        $this->setConfig('http_client.internal_pool', ['min_connections' => 0, 'health_path' => null]);
        try {
            $this->serve(static function ($request, $response) use (&$received) {
                $head = explode("\r\n\r\n", $request->getData(), 2)[0];
                preg_match_all('/^content-type: *([^\r\n]+)/im', $head, $types);
                $received[] = [$request->server['query_string'] ?? '', $types[1], $request->getContent()];
                $response->end('ok');
            }, function (int $port) use ($form, $json, $text, &$expected) {
                $url = "http://127.0.0.1:{$port}/";
                foreach ([[], self::CURL] as $options) {
                    HttpClient::get($url . '?x=1#part', ['page' => 2], [], 3, $options);
                    $expected[] = ['x=1&page=2', [$json], ''];
                    HttpClient::get($url . '#part?ignored=1', $text, [], 3, $options);
                    $expected[] = ['public=ok', [$json], ''];
                    foreach ([
                        [[], [], $form, ''],
                        [(object) ['a' => ['b' => 'a b']], [], $form, 'a%5Bb%5D=a+b'],
                        [$text, [], $json, (string) $text],
                        ['{}', ['Content-Type' => 'old', 'content-type' => 'application/custom'], 'application/custom', '{}'],
                        [['key' => 'b'], ['content-type' => $form . '; charset=UTF-8'], $form . '; charset=UTF-8', 'key=b'],
                    ] as [$data, $headers, $type, $body]) {
                        HttpClient::post($url, $data, $headers, 3, $options);
                        $expected[] = ['', [$type], $body];
                    }
                }
                foreach (['postPooled', 'postInternal'] as $method) {
                    HttpClient::$method($url, ['v' => 1], [], 3);
                    $expected[] = ['', [$form], 'v=1'];
                }
            });
            self::assertSame($expected, $received);
        } finally {
            ElasticHttpPool::shutdown();
        }
    }

    public function testClientSwitchByHostAndByCall(): void
    {
        $ok    = static fn ($request, $response) => $response->end('ok');
        $agent = static fn (array $seen) => array_map(static fn ($s) => isset($s[3]['connection']) ? 'co' : 'curl', $seen);

        //Swoole 客户端固定带 Connection: keep-alive，curl 不带，用来区分实际走的方式
        $seen = $this->serve($ok, function (int $port) {
            HttpClient::post("http://127.0.0.1:{$port}/", 'a');
            $this->setConfig('http_client.transport', ['hosts' => ['127.0.0.1' => self::CURL]]);
            HttpClient::post("http://127.0.0.1:{$port}/", 'b');
            HttpClient::post("http://127.0.0.1:{$port}/", 'c', [], 5, ['client' => 'co']);
            $this->setConfig('http_client.transport', null);
            HttpClient::put("http://127.0.0.1:{$port}/", 'd', [], 5, self::CURL);
        });
        $this->assertSame(['co', 'curl', 'co', 'curl'], $agent($seen));
        $this->assertSame(['a', 'b', 'c', 'd'], array_column($seen, 2));
        $this->assertSame(['POST', 'POST', 'POST', 'PUT'], array_column($seen, 1));
    }

    public function testSameResultAsSwooleClient(): void
    {
        $results = [];
        $this->serve(static function ($request, $response) {
            $response->header('EncryptKey', 'AbC=');
            $response->end('body:' . $request->getContent());
        }, function (int $port) use (&$results) {
            foreach ([[], self::CURL] as $options) {
                $result = HttpClient::post("http://127.0.0.1:{$port}/", 'x', ['merchantId' => '1'], -1, $options);
                unset($result['headers']['date']);
                $results[] = $result;
            }
        });
        $this->assertSame('AbC=', $results[1]['headers']['encryptkey']);
        ksort($results[0]['headers']);
        ksort($results[1]['headers']);
        $this->assertSame($results[0], $results[1]);
    }

    public function testNeverSendsTwice(): void
    {
        foreach ([502, 503, 302] as $status) {
            $seen = $this->serve(static function ($request, $response) use ($status) {
                $response->status($status);
                $response->header('Location', '/again');
                $response->end('x');
            }, fn (int $port) => $this->assertSame($status, HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], -1, self::CURL)['statusCode']));
            $this->assertCount(1, $seen, "status {$status}");
        }

        //应答超时
        $seen = $this->serve(static function ($request, $response) {
            Coroutine::sleep(1.5);
            $response->end('late');
        }, fn (int $port) => $this->assertNotSame(0, HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], 1, self::CURL)['errCode']));
        $this->assertCount(1, $seen);

        //收完即断、应答只发一半
        foreach (['', "HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\nhalf"] as $reply) {
            $this->assertSame(1, $this->rawServe($reply, function (int $port) {
                $result = HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], -1, self::CURL);
                $this->assertNotSame(0, $result['errCode']);
                $this->assertSame('', $result['body']);
            }));
        }
    }

    public function testSlowResponseIsNotCutByConnectTimeout(): void
    {
        $this->serve(static function ($request, $response) {
            Coroutine::sleep(1.5);
            $response->end('slow');
        }, fn (int $port) => $this->assertSame('slow', HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], -1, self::CURL + ['connect_timeout' => 1])['body']));
    }

    public function testFractionalTimeout(): void
    {
        $this->serve(static function ($request, $response) {
            Coroutine::sleep(2);
            $response->end('late');
        }, function (int $port) {
            $start = microtime(true);
            $this->assertSame(CURLE_OPERATION_TIMEDOUT, HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], 0.5, self::CURL)['errCode']);
            $this->assertLessThan(1.5, microtime(true) - $start);
        });
    }

    public function testHttpVersion(): void
    {
        $ok   = static fn ($request, $response) => $response->end('ok');
        $call = static fn (int $port, array $options) => HttpClient::curlRequest("https://localhost:{$port}/", 'p', 'POST', [], 5, false, $options);
        $seen = $this->serve($ok, function (int $port) use ($call) {
            foreach ([[], ['http_version' => '1.1'], ['http_version' => 1.1], ['http_version' => 'bad'], ['http_version' => []], ['http_version' => '2'], ['http_version' => 2]] as $options) {
                $this->assertSame('ok', $call($port, $options)['body']);
            }
            //按域名配置
            $this->setConfig('http_client.transport', ['hosts' => ['localhost' => ['http_version' => '2']]]);
            $this->assertSame('ok', $call($port, [])['body']);
        }, true);
        $h1 = 'HTTP/1.1';
        $this->assertSame([$h1, $h1, $h1, $h1, $h1, 'HTTP/2', 'HTTP/2', 'HTTP/2'], array_column($seen, 0));

        //对端只支持 1.1（明文）时，http_version=2 自动用 1.1
        $seen = $this->serve($ok, static fn (int $port) => HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], 5, self::CURL + ['http_version' => '2']));
        $this->assertSame([$h1], array_column($seen, 0));
    }

    public function testSwitchesToReachableIpAndSendsOnce(): void
    {
        if (!is_writable('/etc/hosts')) {
            $this->markTestSkipped('/etc/hosts is not writable');
        }
        //服务只监听列表里最后一个地址，其余拒绝连接；超过 16 个地址也要正常。
        //不用 127.0.0.1：curl 的解析库按 IP 合并 hosts，会把它归到 localhost 名下
        $lines = '';
        for ($i = 69; $i >= 50; --$i) {
            $lines .= "127.0.0.{$i} many.test\n";
        }
        file_put_contents('/etc/hosts', $lines, FILE_APPEND);
        try {
            $seen = $this->serve(static fn ($request, $response) => $response->end('ok'), function (int $port) {
                for ($i = 0; $i < 5; ++$i) {
                    $this->assertSame('ok', HttpClient::post("http://many.test:{$port}/", (string) $i, [], -1, self::CURL)['body']);
                }
                //Swoole 客户端只连第一个地址：连不上，且请求没有发出
                $this->assertSame(-1, HttpClient::post("http://many.test:{$port}/", 'co', [], 5)['statusCode']);
            }, false, '127.0.0.50');
        } finally {
            file_put_contents('/etc/hosts', str_replace($lines, '', (string) file_get_contents('/etc/hosts')));
        }
        $this->assertSame(['0', '1', '2', '3', '4'], array_column($seen, 2));
    }

    public function testDoesNotBlockOtherCoroutines(): void
    {
        $ticks = 0;
        $this->serve(static function ($request, $response) {
            Coroutine::sleep(0.5);
            $response->end('ok');
        }, function (int $port) use (&$ticks) {
            $running = true;
            Coroutine::create(static function () use (&$ticks, &$running) {
                while ($running) {
                    Coroutine::sleep(0.01);
                    ++$ticks;
                }
            });
            HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], 5, self::CURL);
            $running = false;
        });
        $this->assertGreaterThan(20, $ticks);
    }

    public function testFallsBackToSwooleClientWithoutNativeCurlHook(): void
    {
        Runtime::setHookFlags(SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_NATIVE_CURL);
        $seen = $this->serve(static function ($request, $response) {
            $response->status(502);
            $response->end('x');
        }, function (int $port) {
            //回退时即使配置了 max_retries 也只发一次
            $result = HttpClient::post("http://127.0.0.1:{$port}/", 'p', [], 5, self::CURL + ['max_retries' => 3]);
            $this->assertSame(502, $result['statusCode']);
        });
        $this->assertCount(1, $seen);
        $this->assertArrayHasKey('connection', $seen[0][3]);
    }

    /** 正文传 null 按空正文发送；连接复用时不能带上前一次的正文 */
    public function testNullBody(): void
    {
        $seen = $this->serve(static fn ($request, $response) => $response->end('ok'), function (int $port) {
            $url = "http://127.0.0.1:$port/";
            foreach (['put', 'patch', 'delete', 'post'] as $method) {
                foreach ([[], self::CURL] as $options) {
                    $this->assertSame('ok', HttpClient::$method($url, null, [], 3, $options)['body']);
                }
                $this->assertSame('ok', HttpClient::requestPooled($url, 'before', $method, [], 3)['body']);
                $this->assertSame('ok', HttpClient::requestPooled($url, null, $method, [], 3)['body']);
            }
            ElasticHttpPool::shutdown();
        });
        $expected = [];
        foreach (['PUT', 'PATCH', 'DELETE', 'POST'] as $method) {
            array_push($expected, [$method, ''], [$method, ''], [$method, 'before'], [$method, '']);
        }
        $this->assertSame($expected, array_map(static fn ($item) => [$item[1], $item[2]], $seen));
    }

    public function testPoolIgnoresOwnKeys(): void
    {
        $before = count(ElasticHttpPool::statistics());
        $seen   = $this->serve(static fn ($request, $response) => $response->end('ok'), function (int $port) {
            foreach ([[], self::CURL + ['http_version' => '2']] as $transport) {
                $this->assertSame('ok', HttpClient::requestSdkPooled("http://127.0.0.1:{$port}/", 'p', 'POST', [], 5, $transport)['body']);
            }
        });
        $this->assertCount(2, $seen);
        $this->assertCount($before + 1, ElasticHttpPool::statistics());
        ElasticHttpPool::shutdown();
    }
}
