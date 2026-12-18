<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Tools\Http\HttpClient;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\Socket;

class HttpClientTransportTest extends TestCase
{
    private static function call(string $method, ...$args)
    {
        return (new \ReflectionMethod(HttpClient::class, $method))->invoke(null, ...$args);
    }

    public function testTransportPrecedence(): void
    {
        $this->setConfig('http_client.transport', [
            'default' => ['ssl_ecdh_curve' => 'P-256', 'connect_timeout' => 3],
            'hosts'   => ['Pay.Example.com' => ['ssl_ecdh_curve' => 'X25519:P-256:P-384']],
        ]);
        //域名不区分大小写；hosts 覆盖 default
        $this->assertSame(['ssl_ecdh_curve' => 'X25519:P-256:P-384', 'connect_timeout' => 3], self::call('transportFor', 'pay.example.COM'));
        $this->assertSame(['ssl_ecdh_curve' => 'P-256', 'connect_timeout' => 3], self::call('transportFor', 'other.example.com'));

        //连接池：hosts > 池配置 transport > default > 内置校验默认
        $this->setConfig('http_client.driver_pool', ['transport' => ['ssl_ecdh_curve' => 'X448', 'ssl_cafile' => '/ca.pem']]);
        $this->assertSame(
            ['ssl_verify_peer' => true, 'ssl_allow_self_signed' => false, 'ssl_ecdh_curve' => 'X25519:P-256:P-384', 'connect_timeout' => 3, 'ssl_cafile' => '/ca.pem'],
            self::call('poolOptions', 'driver', 'https://pay.example.com/x')['transport']
        );
        $this->assertSame('X448', self::call('poolOptions', 'driver', 'https://other.example.com/x')['transport']['ssl_ecdh_curve']);

        //池没配 transport 时，全局 default 的 TLS 项不被内置默认盖掉（与普通协程请求一致）
        $this->setConfig('http_client.driver_pool', []);
        $this->setConfig('http_client.transport', ['default' => ['ssl_verify_peer' => false, 'ssl_cafile' => '/g.pem']]);
        $this->assertSame(
            ['ssl_verify_peer' => false, 'ssl_allow_self_signed' => false, 'ssl_cafile' => '/g.pem'],
            self::call('poolOptions', 'driver', 'https://other.example.com/x')['transport']
        );

        //未配置：空数组，行为不变
        $this->setConfig('http_client.transport', null);
        $this->assertSame([], self::call('transportFor', 'pay.example.com'));
    }

    /**
     * 本地起一个只读首包的 TCP 服务，返回客户端发来的 TLS ClientHello 记录长度。
     * OpenSSL 3.5 默认带 X25519MLKEM768 密钥份额，首包约 1.5 KB；限定传统组后约 300 字节。
     */
    private function clientHelloLength(callable $send): int
    {
        $server = new Socket(AF_INET, SOCK_STREAM, 0);
        $server->bind('127.0.0.1', 0);
        $server->listen(8);
        $port = $server->getsockname()['port'];
        $chan = new Channel(1);
        Coroutine::create(function () use ($server, $chan) {
            $conn = $server->accept(5);
            $head = $conn ? $conn->recvAll(5, 5) : '';
            $chan->push(strlen((string) $head) === 5 ? unpack('n', substr($head, 3, 2))[1] : -1);
            $conn && $conn->close();
        });
        $send("https://localhost:{$port}/x");
        $len = $chan->pop(5);
        $server->close();
        //必须真的收到了 TLS 记录头，否则握手前就失败的情况也会满足后面的长度上限
        $this->assertIsInt($len, 'no ClientHello received');
        $this->assertGreaterThan(0, $len, 'no ClientHello received');
        return $len;
    }

    public function testEcdhCurveOptionShrinksClientHelloOnBothPaths(): void
    {
        $co = fn (array $options) => fn (string $url) => HttpClient::post($url, '{}', [], 2, $options);
        $default = $this->clientHelloLength($co([]));
        $limited = $this->clientHelloLength($co(['ssl_ecdh_curve' => 'X25519:P-256:P-384']));
        $this->assertGreaterThan(1000, $default, 'OpenSSL 3.5 default ClientHello carries the ML-KEM key share');
        $this->assertLessThan(600, $limited);

        //按域名配置同样生效（协程路径、curl 路径）
        $this->setConfig('http_client.transport', ['hosts' => ['localhost' => ['ssl_ecdh_curve' => 'X25519:P-256:P-384']]]);
        $this->assertLessThan(600, $this->clientHelloLength($co([])));
        $this->assertLessThan(600, $this->clientHelloLength(fn (string $url) => HttpClient::curlRequest($url, '{}', 'POST', [], 2)));
    }

    public function testCurlPathSendsClientCertificateFromMemory(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'fixture'], $key), null, $key, 1);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);

        //有效证书与私钥：从内存加载后正常发出握手
        $this->assertGreaterThan(0, $this->clientHelloLength(fn (string $url) => HttpClient::curlRequest($url, '{}', 'POST', [], 2, true,
            ['ssl_cert_blob' => $certPem, 'ssl_key_blob' => $keyPem])));

        //无效证书内容：curl 在握手前即报证书错误，证明选项确实生效
        $server = new Socket(AF_INET, SOCK_STREAM, 0);
        $server->bind('127.0.0.1', 0);
        $server->listen(8);
        $port = $server->getsockname()['port'];
        $response = HttpClient::curlRequest("https://localhost:{$port}/x", '{}', 'POST', [], 2, true, ['ssl_cert_blob' => 'invalid', 'ssl_key_blob' => 'invalid']);
        $server->close();
        $this->assertSame(CURLE_SSL_CERTPROBLEM, $response['errCode']);
    }
}
