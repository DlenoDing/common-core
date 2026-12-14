<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Tools\Crypt\OpenSslKeyCache;

/**
 * 证书、密钥解析结果缓存（临时生成的 RSA 密钥和自签证书）。由 pay-gate 迁入。
 * 重点：同内容命中同一对象；内容变了得到新对象（证书变更自动生效）；到期重新解析；解析失败不缓存；超过上限全部清空。
 * @internal
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
class OpenSslKeyCacheTest extends TestCase
{
    private const PASSWORD = 'fixture-pass';

    protected function setUp(): void
    {
        self::setCache([]);
    }

    protected function tearDown(): void
    {
        self::setCache([]);
        parent::tearDown();
    }

    public function testSameContentHitsSameObjectAndChangedContentParsesAgain(): void
    {
        [$priA, $pubA, $certA, $pfxA] = self::fixture();
        [$priB, $pubB, $certB, $pfxB] = self::fixture();

        $key = OpenSslKeyCache::privateKey($priA);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        self::assertSame($key, OpenSslKeyCache::privateKey($priA));
        self::assertSame(OpenSslKeyCache::publicKey($pubA), OpenSslKeyCache::publicKey($pubA));
        self::assertSame(OpenSslKeyCache::x509($certA), OpenSslKeyCache::x509($certA));
        $p12 = OpenSslKeyCache::pkcs12($pfxA, self::PASSWORD);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $p12['pkey']);
        self::assertInstanceOf(\OpenSSLCertificate::class, $p12['cert']);
        self::assertSame($p12, OpenSslKeyCache::pkcs12($pfxA, self::PASSWORD));

        //换了证书（内容不同）：拿到的是新证书解析出的对象，不是旧缓存
        $newKey = OpenSslKeyCache::privateKey($priB);
        self::assertNotSame($key, $newKey);
        self::assertSame(self::publicPem($newKey), $pubB);
        self::assertSame(self::publicPem(OpenSslKeyCache::publicKey($pubB)), $pubB);
        self::assertSame(openssl_x509_parse($certB)['serialNumber'], openssl_x509_parse(OpenSslKeyCache::x509($certB))['serialNumber']);
        $newP12 = OpenSslKeyCache::pkcs12($pfxB, self::PASSWORD);
        self::assertSame(self::publicPem($newP12['pkey']), $pubB);
        //两套证书、四种类型各一条
        self::assertCount(8, self::cache());
    }

    public function testSameContentWithDifferentPasswordIsSeparateEntry(): void
    {
        [, , , $pfx] = self::fixture();
        self::assertNotFalse(OpenSslKeyCache::pkcs12($pfx, self::PASSWORD));
        self::assertFalse(OpenSslKeyCache::pkcs12($pfx, 'wrong-pass'));
        self::assertCount(1, self::cache());
    }

    public function testExpiredEntryIsParsedAgain(): void
    {
        [$pri] = self::fixture();
        $first = OpenSslKeyCache::privateKey($pri);
        $cache = self::cache();
        $key   = array_key_first($cache);
        self::assertGreaterThanOrEqual(time() + OpenSslKeyCache::TTL - 1, $cache[$key][0]);

        //未到期仍命中
        $cache[$key][0] = time() + 1;
        self::setCache($cache);
        self::assertSame($first, OpenSslKeyCache::privateKey($pri));

        //到期后重新解析，得到新对象并重新计时
        $cache[$key][0] = time();
        self::setCache($cache);
        $second = OpenSslKeyCache::privateKey($pri);
        self::assertNotSame($first, $second);
        self::assertSame(self::publicPem($first), self::publicPem($second));
        self::assertGreaterThanOrEqual(time() + OpenSslKeyCache::TTL - 1, self::cache()[$key][0]);
    }

    public function testParseFailureIsNotCached(): void
    {
        [$pri, , , $pfx] = self::fixture();
        self::assertFalse(OpenSslKeyCache::privateKey('not a key'));
        self::assertFalse(OpenSslKeyCache::publicKey('not a key'));
        //openssl_x509_read 失败时 PHP 自带一条 warning（测试环境转成 ErrorException），与原来直接调用一致；同样不缓存
        set_error_handler(static function (int $no, string $msg, string $file, int $line) {
            throw new \ErrorException($msg, 0, $no, $file, $line);
        });
        try {
            OpenSslKeyCache::x509('not a cert');
            self::fail('invalid cert must fail');
        } catch (\ErrorException $e) {
            self::assertStringContainsString('X.509 Certificate cannot be retrieved', $e->getMessage());
        } finally {
            restore_error_handler();
        }
        self::assertFalse(OpenSslKeyCache::pkcs12('not a pfx', self::PASSWORD));
        self::assertFalse(OpenSslKeyCache::pkcs12($pfx, 'wrong-pass'));
        //带密码的私钥：密码错误失败不缓存，密码正确照常解析
        openssl_pkey_export(openssl_pkey_get_private($pri), $encrypted, self::PASSWORD);
        self::assertFalse(OpenSslKeyCache::privateKey($encrypted, 'wrong-pass'));
        self::assertSame([], self::cache());
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, OpenSslKeyCache::privateKey($encrypted, self::PASSWORD));
        self::assertCount(1, self::cache());
    }

    /** 写入新条目时顺带清掉已到期的条目，换下来的旧证书对象不会一直留在内存里 */
    public function testExpiredEntriesArePurgedOnInsert(): void
    {
        [$priA] = self::fixture();
        [$priB] = self::fixture();
        OpenSslKeyCache::privateKey($priA);
        $cache = self::cache();
        $cache[array_key_first($cache)][0] = time();
        self::setCache($cache);
        OpenSslKeyCache::privateKey($priB);
        self::assertCount(1, self::cache());
    }

    /** 非字符串内容（如 base64 解码失败的 false）不走缓存，原样交给 openssl 函数；null 密码和空串密码分开缓存 */
    public function testNonStringInputIsNotCachedAndNullPasswordIsSeparate(): void
    {
        [$pri, , , $pfx] = self::fixture();
        self::assertFalse(OpenSslKeyCache::pkcs12(false, self::PASSWORD));
        self::assertFalse(OpenSslKeyCache::privateKey(false));
        self::assertSame([], self::cache());

        $withNull  = OpenSslKeyCache::privateKey($pri);
        $withEmpty = OpenSslKeyCache::privateKey($pri, '');
        self::assertNotSame($withNull, $withEmpty);
        self::assertCount(2, self::cache());

        //私钥密码不是字符串（false）时直接解析、不缓存
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, OpenSslKeyCache::privateKey($pri, false));
        self::assertCount(2, self::cache());

        //PFX 密码不是字符串时直接读取、不缓存
        $p12 = OpenSslKeyCache::pkcs12($pfx, 123);
        self::assertFalse($p12);
        self::assertCount(2, self::cache());
    }

    public function testOverLimitClearsAll(): void
    {
        [, $pub] = self::fixture();
        //用同一公钥加不同的尾部空白造出不同内容（OpenSSL 解析结果相同，缓存键不同）
        $first = OpenSslKeyCache::publicKey($pub);
        for ($i = 1; $i < OpenSslKeyCache::MAX_ENTRIES; $i++) {
            OpenSslKeyCache::publicKey($pub . str_repeat("\n", $i));
        }
        self::assertCount(OpenSslKeyCache::MAX_ENTRIES, self::cache());
        self::assertSame($first, OpenSslKeyCache::publicKey($pub));

        //第 65 个：先全部清空再放入，只剩这一条
        OpenSslKeyCache::publicKey($pub . str_repeat("\n", OpenSslKeyCache::MAX_ENTRIES));
        self::assertCount(1, self::cache());
        self::assertNotSame($first, OpenSslKeyCache::publicKey($pub));
    }

    public function testBitsAreCachedAndFailuresReturnZero(): void
    {
        [$pri, $pub] = self::fixture();
        self::assertSame(2048, OpenSslKeyCache::bits($pri, true));
        self::assertSame(2048, OpenSslKeyCache::bits($pub, false));
        self::assertSame(2048, OpenSslKeyCache::bits($pri, true));
        //私钥、公钥各一条，位数各一条
        self::assertCount(4, self::cache());
        self::assertSame(0, @OpenSslKeyCache::bits('not a key', true));
        self::assertSame(0, OpenSslKeyCache::bits(false, false));
        self::assertCount(4, self::cache());
    }

    public function testTtlAndLimitAreConfigurable(): void
    {
        $this->setConfig('crypt.key_cache', ['ttl' => 30, 'max_entries' => 2]);
        [, $pub] = self::fixture();
        OpenSslKeyCache::publicKey($pub);
        self::assertLessThanOrEqual(time() + 30, self::cache()[array_key_first(self::cache())][0]);
        OpenSslKeyCache::publicKey($pub . "\n");
        OpenSslKeyCache::publicKey($pub . "\n\n");
        self::assertCount(1, self::cache());
    }

    /** 没有配置容器（命令行脚本、独立进程测试）时用默认值，不抛异常 */
    public function testWorksWithoutConfigInContainer(): void
    {
        $original = \Hyperf\Context\ApplicationContext::getContainer();
        \Hyperf\Context\ApplicationContext::setContainer(new class implements \Psr\Container\ContainerInterface {
            public function get(string $id)
            {
                throw new \RuntimeException("{$id} is missing in container.");
            }

            public function has(string $id): bool
            {
                return false;
            }
        });
        try {
            [$pri] = self::fixture();
            self::assertInstanceOf(\OpenSSLAsymmetricKey::class, OpenSslKeyCache::privateKey($pri));
            self::assertGreaterThanOrEqual(time() + OpenSslKeyCache::TTL - 1, self::cache()[array_key_first(self::cache())][0]);
            $transport = (new \ReflectionMethod(\Dleno\CommonCore\Tools\Http\HttpClient::class, 'transportFor'))->invoke(null, 'example.com');
            self::assertSame([], $transport);
        } finally {
            \Hyperf\Context\ApplicationContext::setContainer($original);
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string} [私钥PEM, 公钥PEM, 证书PEM, PFX 二进制]
     */
    private static function fixture(): array
    {
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $privateKey);
        //镜像的 OPENSSL_CONF 只启用 provider，没有 [req] 段，生成证书请求时另给一份最小配置
        $file = sys_get_temp_dir() . '/keycache-test-openssl.cnf';
        file_put_contents($file, "[req]\ndistinguished_name = dn\n[dn]\n");
        $config = ['digest_alg' => 'sha256', 'config' => $file];
        $csr    = openssl_csr_new(['commonName' => 'keycache-fixture'], $res, $config);
        openssl_x509_export(openssl_csr_sign($csr, null, $res, 1, $config, random_int(1, PHP_INT_MAX)), $cert);
        openssl_pkcs12_export($cert, $pfx, $privateKey, self::PASSWORD);
        return [$privateKey, openssl_pkey_get_details($res)['key'], $cert, $pfx];
    }

    private static function publicPem(\OpenSSLAsymmetricKey $key): string
    {
        return openssl_pkey_get_details($key)['key'];
    }

    private static function cache(): array
    {
        return (new \ReflectionProperty(OpenSslKeyCache::class, 'cache'))->getValue();
    }

    private static function setCache(array $cache): void
    {
        (new \ReflectionProperty(OpenSslKeyCache::class, 'cache'))->setValue(null, $cache);
    }
}
