<?php

//不声明 strict_types：参数原样传给 openssl_* 函数，类型转换、弃用提示与调用方直接调用 openssl 时一致

namespace Dleno\CommonCore\Tools\Crypt;

/**
 * 证书、密钥解析结果的进程内缓存（每个 worker 一份，static 保存）。
 * 配置（可选）：crypt.key_cache.ttl（秒，默认 600）、crypt.key_cache.max_entries（默认 64）。
 * 为什么要缓存：每次加签、验签、加解密都重新解析 PEM / PKCS#12，OpenSSL 3 下单次解析从几十微秒到 1 ms 以上
 * （部分 PFX 1 ms 以上），高频加签、验签时是 CPU 的主要开销。解析出的私钥、公钥、证书对象只读，可在协程之间共用。
 * 证书变更：缓存键是“类型 + 内容和密码的 sha256”，内容一变下一次调用就解析新内容，不会继续用旧证书。
 * 解析失败不缓存，原样返回 false，由调用方按原来的方式报错。
 */
class OpenSslKeyCache
{
    /**
     * 每条缓存可复用的时效（秒），到期重新解析。证书换了以后缓存键已经不同，新证书立即生效，不靠这个时效；
     * 设时效是为了让换下来的旧证书对象不长期留在内存里：每次写入新条目时顺带清掉已到期的条目。
     */
    public const TTL = 600;

    /**
     * 条目上限。密钥、证书来自配置，种类有限；超过说明出现了意外增长，全部清空重来，不做逐条淘汰。
     */
    public const MAX_ENTRIES = 64;

    /**
     * @var array<string, array{0: int, 1: mixed}> 缓存键 => [到期时间戳, 解析结果]
     */
    private static $cache = [];

    /**
     * PEM 私钥（可带密码），结果同 openssl_pkey_get_private
     * @param string $pem
     * @param string|null $password
     * @return \OpenSSLAsymmetricKey|false
     */
    public static function privateKey($pem, $password = null)
    {
        if ($password !== null && !is_string($password)) {
            //密码不是字符串（如 false）不走缓存，直接按原来的方式解析
            return openssl_pkey_get_private($pem, $password);
        }
        return self::remember('private', $pem, $password, function () use ($pem, $password) {
            return openssl_pkey_get_private($pem, $password);
        });
    }

    /**
     * PEM 公钥或证书中的公钥，结果同 openssl_pkey_get_public
     * @param string $pem
     * @return \OpenSSLAsymmetricKey|false
     */
    public static function publicKey($pem)
    {
        return self::remember('public', $pem, '', function () use ($pem) {
            return openssl_pkey_get_public($pem);
        });
    }

    /**
     * X.509 证书，结果同 openssl_x509_read
     * @param string $pem
     * @return \OpenSSLCertificate|false
     */
    public static function x509($pem)
    {
        return self::remember('x509', $pem, '', function () use ($pem) {
            return openssl_x509_read($pem);
        });
    }

    /**
     * PKCS#12（二进制内容 + 密码），返回与 openssl_pkcs12_read 相同的键名，但 pkey、cert 换成解析好的对象：
     * 原来拿到 PEM 字符串后，每次加签、加解密时 OpenSSL 都要再解析一遍，这里一并缓存。
     * 读取失败返回 false（不缓存）。其中私钥或证书单独解析不了时保留原 PEM 字符串，调用方照原来的方式在用到时报错。
     * 内容或密码不是字符串（如 base64 解码失败的 false、null 密码）时不走缓存，直接按原来的方式读取，报错和弃用提示与原来一致。
     * @param string $content
     * @param string|null $password
     * @return array{pkey?: \OpenSSLAsymmetricKey|string, cert?: \OpenSSLCertificate|string, extracerts?: array}|false
     *         正常是对象；预解析失败或不走缓存时是 openssl_pkcs12_read 原样的 PEM 字符串
     */
    public static function pkcs12($content, $password)
    {
        if (!is_string($content) || !is_string($password)) {
            return openssl_pkcs12_read($content, $certs, $password) ? $certs : false;
        }
        return self::remember('pkcs12', $content, $password, function () use ($content, $password) {
            if (!openssl_pkcs12_read($content, $certs, $password)) {
                return false;
            }
            //预解析解析不了时保留原 PEM，由调用方照原来的方式在用到时报错；屏蔽这里的告警，
            //免得只用私钥的调用方因为预解析证书多出一个原来没有的告警（项目会把告警转成异常）
            if (isset($certs['pkey'])) {
                $certs['pkey'] = @openssl_pkey_get_private($certs['pkey']) ?: $certs['pkey'];
            }
            if (isset($certs['cert'])) {
                $certs['cert'] = @openssl_x509_read($certs['cert']) ?: $certs['cert'];
            }
            return $certs;
        });
    }

    /**
     * 密钥位数（RSA 分块长度用），结果同 openssl_pkey_get_details(...)['bits']；解析失败返回 0（不缓存）。
     * @param string $pem
     * @param bool $private true=私钥（可带密码）；false=公钥或证书
     * @param string|null $password
     */
    public static function bits($pem, bool $private, $password = null): int
    {
        if (!is_string($pem) || ($password !== null && !is_string($password))) {
            return 0;
        }
        $bits = self::remember($private ? 'private-bits' : 'public-bits', $pem, $private ? $password : '', function () use ($pem, $private, $password) {
            $key = $private ? self::privateKey($pem, $password) : self::publicKey($pem);
            if ($key === false) {
                return false;
            }
            $details = openssl_pkey_get_details($key);
            $bits    = (int) ($details['bits'] ?? 0);
            return $bits > 0 ? $bits : false;
        });
        return $bits === false ? 0 : (int) $bits;
    }

    /**
     * 按"类型 + sha256(内容 + \0 + 密码)"取缓存，没有或已到期就解析；解析失败（false）不缓存。
     * 类型放进键里，是因为同一段内容按私钥、公钥、证书解析得到的是不同对象。
     * @return mixed
     */
    private static function remember(string $type, $content, $password, callable $parse)
    {
        if (!is_string($content)) {
            //非字符串（false、null 等）不缓存，原样交给 openssl 函数，报错与原来一致
            return $parse();
        }
        //null 密码和空字符串密码分开缓存：两者传给 openssl 函数时行为不一定相同
        $key = $type . ':' . hash('sha256', $content . "\0" . ($password === null ? 'N' : 'S' . $password));
        $now = time();
        if (isset(self::$cache[$key])) {
            if (self::$cache[$key][0] > $now) {
                return self::$cache[$key][1];
            }
            unset(self::$cache[$key]);
        }
        $parsed = $parse();
        if ($parsed === false) {
            return false;
        }
        foreach (self::$cache as $k => $item) {
            if ($item[0] <= $now) {
                unset(self::$cache[$k]);
            }
        }
        if (count(self::$cache) >= self::maxEntries()) {
            self::$cache = [];
        }
        self::$cache[$key] = [$now + self::ttl(), $parsed];
        return $parsed;
    }

    private static function ttl(): int
    {
        $ttl = self::optionalConfig('crypt.key_cache.ttl', self::TTL);
        return is_numeric($ttl) && (int) $ttl > 0 ? (int) $ttl : self::TTL;
    }

    private static function maxEntries(): int
    {
        $max = self::optionalConfig('crypt.key_cache.max_entries', self::MAX_ENTRIES);
        return is_numeric($max) && (int) $max > 0 ? (int) $max : self::MAX_ENTRIES;
    }

    /**
     * 读配置；没有容器或容器里没有配置（命令行脚本、独立进程测试）时用默认值，不抛异常
     */
    private static function optionalConfig(string $key, mixed $default): mixed
    {
        if (!\Hyperf\Context\ApplicationContext::hasContainer()
            || !\Hyperf\Context\ApplicationContext::getContainer()->has(\Hyperf\Contract\ConfigInterface::class)) {
            return $default;
        }
        return \Hyperf\Config\config($key, $default);
    }
}
