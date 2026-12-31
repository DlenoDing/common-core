<?php

namespace Dleno\CommonCore\Tools\Http;

use Dleno\CommonCore\Tools\Logger;
use Hyperf\Coroutine\Coroutine;

/**
 * HTTP 客户端封装:协程内走 Swoole Coroutine Client(传输参数 client=curl 的域名走协程 curl),非协程内走 curl。
 * 返回结构固定为 ['statusCode','headers','body','errCode','errMsg']。
 */
class HttpClient
{
    //默认超时(秒)。安全兜底,避免慢/挂起后端把协程永久阻塞;
    //调用方仍可显式传 -1 表示"永不超时"(自担风险)。
    private const DEFAULT_TIMEOUT = 30;

    //连接阶段超时(秒)。协程客户端、curl、连接池一致;可经 http_client.transport 或调用参数 connect_timeout 覆盖。
    private const DEFAULT_CONNECT_TIMEOUT = 5;

    //只由本类使用、不能传给 Swoole 客户端和连接池的传输参数
    public const OWN_TRANSPORT_KEYS = ['client' => true, 'http_version' => true];

    private static $defaultHeader = [
        'Host'            => '',
        'User-Agent'      => 'Mozilla/4.0 (compatible; MSIE 5.01; Windows NT 5.0)',
        'Accept'          => '*',
        'Accept-Encoding' => 'gzip',
        'Content-Type'    => 'application/json; charset=utf-8',
    ];

    /**
     * GET 请求。
     * @param string $url
     * @param string|array|object|null|false $data query 参数;字符串 '0'/数字 0 会作为有效查询值保留
     * @param array $header
     * @param int $timeout 秒;-1 表示协程客户端不超时,curl 路径 <=0 表示不设超时
     * @param array $options 传输参数(Swoole 协程客户端 set() 的选项名,如 ssl_ecdh_curve、connect_timeout),优先于 http_client.transport 配置;curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile 及客户端证书内容 ssl_cert_blob、ssl_key_blob;另有 client(co/curl)、http_version(仅 curl,默认 1.1;2 可能自动重发,不能用于扣款、退款、转账)
     * @return array{statusCode:int,headers:array,body:string,errCode:int,errMsg:string}
     */
    public static function get(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT, array $options = [])
    {
        if (Coroutine::inCoroutine()) {
            return self::coRequest($url, $data, 'GET', $header, $timeout, $options);
        } else {
            return self::curlRequest($url, $data, 'GET', $header, $timeout, true, $options);
        }
    }

    /**
     * POST 请求。
     * @param string $url
     * @param string|array|object|null $data 请求体
     * @param array $header
     * @param int $timeout 秒
     * @param array $options 传输参数(Swoole 协程客户端 set() 的选项名,如 ssl_ecdh_curve、connect_timeout),优先于 http_client.transport 配置;curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile 及客户端证书内容 ssl_cert_blob、ssl_key_blob;另有 client(co/curl)、http_version(仅 curl,默认 1.1;2 可能自动重发,不能用于扣款、退款、转账)
     * @return array{statusCode:int,headers:array,body:string,errCode:int,errMsg:string}
     */
    public static function post(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT, array $options = [])
    {
        if (Coroutine::inCoroutine()) {
            return self::coRequest($url, $data, 'POST', $header, $timeout, $options);
        } else {
            return self::curlRequest($url, $data, 'POST', $header, $timeout, true, $options);
        }
    }

    /** 网关间通信：无业务连接上限，有效连接保底默认 5；业务请求绝不重发。 */
    public static function postInternal(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT)
    {
        if (!Coroutine::inCoroutine()) return self::curlRequest($url, $data, 'POST', $header, $timeout, true);
        return self::pooledRequest('internal', $url, $data, 'POST', $header, $timeout);
    }

    /** Explicit opt-in for approved Driver application/query call sites. Legacy methods stay unchanged. */
    public static function getPooled(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT)
    {
        return self::requestPooled($url, $data, 'GET', $header, $timeout);
    }

    public static function postPooled(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT)
    {
        return self::requestPooled($url, $data, 'POST', $header, $timeout);
    }

    public static function putPooled(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT)
    {
        return self::requestPooled($url, $data, 'PUT', $header, $timeout);
    }

    public static function requestPooled(string $url, $data, string $method, array $header = [], $timeout = self::DEFAULT_TIMEOUT)
    {
        $method = strtoupper($method);
        if ($method === 'GET') {
            $url = explode('#', $url, 2)[0];
            $query = self::buildQuery($data);
            if ($query !== '') $url .= (str_contains($url, '?') ? '&' : '?') . $query;
            $data = '';
        }
        if (!Coroutine::inCoroutine()) return self::curlRequest($url, $data, $method, $header, $timeout);
        return self::pooledRequest('driver', $url, $data, $method, $header, $timeout);
    }

    /** SDK transport: preserve SDK headers exactly; retain its TLS settings and response bytes. */
    public static function requestSdkPooled(string $url, $data, string $method, array $header, $timeout = 30, array $transport = [])
    {
        if (!Coroutine::inCoroutine()) throw new \LogicException('Pooled SDK transport requires a coroutine');
        $options = self::poolOptions('driver', $url);
        $options['transport'] = array_replace($options['transport'], $transport);
        return ElasticHttpPool::request('driver', $url, $data, $method, $header, $timeout, $options);
    }

    /** 合并默认头并编码表单。SDK 请求由调用者提供完整报文，不经过这里。 */
    private static function prepareRequest(string $host, string $method, $data, array $headers): array
    {
        $merged = array_merge(self::$defaultHeader, ['Host' => $host]);
        if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            if ($data instanceof \Stringable) {
                $data = (string) $data;
            } elseif (is_array($data) || is_object($data)) {
                // 先编码，避免 Swoole 对数组自动追加第二个 Content-Type。
                $merged['Content-Type'] = 'application/x-www-form-urlencoded';
                $data = http_build_query($data);
            }
        }
        $names = array_combine(array_map('strtolower', array_keys($merged)), array_keys($merged));
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            $canonical = $names[$lower] ?? $name;
            $merged[$canonical] = $value;
            $names[$lower] = $canonical;
        }
        return [$data, $merged];
    }

    private static function pooledRequest(string $kind, string $url, $data, string $method, array $headers, $timeout): array
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || empty($parsed['host'])) throw new \InvalidArgumentException('Invalid pooled HTTP URL');
        $host = $parsed['host'];
        if ($kind === 'internal' && isset($parsed['port'])
            && $parsed['port'] !== (($parsed['scheme'] ?? '') === 'https' ? 443 : 80)) $host .= ':' . $parsed['port'];
        [$data, $headers] = self::prepareRequest($host, $method, $data, $headers);
        $options = self::poolOptions($kind, $url);
        if ($kind === 'internal') $options['transport'] = array_replace($options['transport'], [
            'ssl_verify_peer' => true, 'ssl_allow_self_signed' => false,
        ]);
        $response = ElasticHttpPool::request($kind, $url, $data, $method, $headers, $timeout, $options);
        if ($kind === 'internal') {
            // Preserve postInternal's existing Guzzle-compatible multi-value header shape.
            foreach ($response['headers'] as &$value) $value = is_array($value) ? $value : [$value];
            unset($value);
        }
        return $response;
    }

    private static function poolOptions(string $kind, string $url): array
    {
        $options = array_replace([
            'min_connections' => $kind === 'internal' ? 5 : 2,
            'connect_timeout' => 5, 'max_idle_time' => 60, 'heartbeat' => 20,
            'health_path' => $kind === 'internal' ? '/' : null,
            'health_method' => 'GET',
            'transport' => [],
        ], \Hyperf\Config\config('http_client.' . $kind . '_pool', []));
        $parsed = parse_url($url);
        //transport 优先级：http_client.transport.hosts[域名] > 池配置 transport > http_client.transport.default > 内置默认
        //(超时、ssl_host_name 等仍由 ElasticHttpPool 按请求强制,不受这里影响)
        $transport = self::transportConfig();
        $options['transport'] = array_replace(
            ['ssl_verify_peer' => true, 'ssl_allow_self_signed' => false],
            $transport['default'],
            $options['transport'],
            $transport['hosts'][strtolower((string) ($parsed['host'] ?? ''))] ?? []
        );
        $origin = ($parsed['scheme'] ?? '') . '://' . strtolower($parsed['host'] ?? '') . ':'
            . ($parsed['port'] ?? (($parsed['scheme'] ?? '') === 'https' ? 443 : 80));
        $targets = array_change_key_case($options['health_targets'] ?? [], CASE_LOWER);
        $options['health_targets'] = $targets;
        $health = $targets[$origin] ?? null;
        if (is_array($health)) {
            $options['health_path'] = $health['path'] ?? null;
            $options['health_method'] = $health['method'] ?? 'HEAD';
        }
        return $options;
    }

    /**
     * PUT 请求。
     * @param string $url
     * @param string|array|object|null $data 请求体
     * @param array $header
     * @param int $timeout 秒
     * @param array $options 传输参数(Swoole 协程客户端 set() 的选项名,如 ssl_ecdh_curve、connect_timeout),优先于 http_client.transport 配置;curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile 及客户端证书内容 ssl_cert_blob、ssl_key_blob;另有 client(co/curl)、http_version(仅 curl,默认 1.1;2 可能自动重发,不能用于扣款、退款、转账)
     * @return array{statusCode:int,headers:array,body:string,errCode:int,errMsg:string}
     */
    public static function put(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT, array $options = [])
    {
        if (Coroutine::inCoroutine()) {
            return self::coRequest($url, $data, 'PUT', $header, $timeout, $options);
        } else {
            return self::curlRequest($url, $data, 'PUT', $header, $timeout, true, $options);
        }
    }

    /**
     * PATCH 请求。
     * @param string $url
     * @param string|array|object|null $data 请求体
     * @param array $header
     * @param int $timeout 秒
     * @param array $options 传输参数(Swoole 协程客户端 set() 的选项名,如 ssl_ecdh_curve、connect_timeout),优先于 http_client.transport 配置;curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile 及客户端证书内容 ssl_cert_blob、ssl_key_blob;另有 client(co/curl)、http_version(仅 curl,默认 1.1;2 可能自动重发,不能用于扣款、退款、转账)
     * @return array{statusCode:int,headers:array,body:string,errCode:int,errMsg:string}
     */
    public static function patch(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT, array $options = [])
    {
        if (Coroutine::inCoroutine()) {
            return self::coRequest($url, $data, 'PATCH', $header, $timeout, $options);
        } else {
            return self::curlRequest($url, $data, 'PATCH', $header, $timeout, true, $options);
        }
    }

    /**
     * DELETE 请求。
     * @param string $url
     * @param string|array|object|null $data 请求体
     * @param array $header
     * @param int $timeout 秒
     * @param array $options 传输参数(Swoole 协程客户端 set() 的选项名,如 ssl_ecdh_curve、connect_timeout),优先于 http_client.transport 配置;curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile 及客户端证书内容 ssl_cert_blob、ssl_key_blob;另有 client(co/curl)、http_version(仅 curl,默认 1.1;2 可能自动重发,不能用于扣款、退款、转账)
     * @return array{statusCode:int,headers:array,body:string,errCode:int,errMsg:string}
     */
    public static function delete(string $url, $data, array $header = [], $timeout = self::DEFAULT_TIMEOUT, array $options = [])
    {
        if (Coroutine::inCoroutine()) {
            return self::coRequest($url, $data, 'DELETE', $header, $timeout, $options);
        } else {
            return self::curlRequest($url, $data, 'DELETE', $header, $timeout, true, $options);
        }
    }

    /**
     * 协程客户端发送请求。
     * 返回 ['statusCode','headers','body','errCode','errMsg']：
     *   - 成功 errCode=0；
     *   - 失败 statusCode 为 Swoole 负值(-1连接失败/-2超时/-3服务端重置/-4发送失败)，errCode/errMsg 为底层原因。
     * @param string $url
     * @param string|array|object|null|false $data 请求体或 GET query 参数
     * @param string $method HTTP 方法
     * @param array $header
     * @param int $timeout 秒；-1 表示不超时
     * @param array $options 传输参数(Swoole 协程客户端 set() 的选项名,如 ssl_ecdh_curve、connect_timeout),优先于 http_client.transport 配置;curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile 及客户端证书内容 ssl_cert_blob、ssl_key_blob;另有 client(co/curl)、http_version(仅 curl,默认 1.1;2 可能自动重发,不能用于扣款、退款、转账)
     * @return array{statusCode:int,headers:array,body:string,errCode:int,errMsg:string}
     */
    public static function coRequest(string $url, $data, $method = 'POST', array $header = [], $timeout = self::DEFAULT_TIMEOUT, array $options = [])
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || empty($parsed['host'])) {
            throw new \InvalidArgumentException("Invalid URL: {$url}");
        }
        //只在发送前选一次;选定后无论结果如何都不换另一种方式再发
        if ((array_replace(self::transportFor($parsed['host']), $options)['client'] ?? 'co') === 'curl') {
            if (self::coroutineCurlEnabled()) {
                return self::curlRequest($url, $data, $method, $header, $timeout, true, $options);
            }
            Logger::stdoutLog()->warning("HttpClient client=curl ignored [{$parsed['host']}]: SWOOLE_HOOK_NATIVE_CURL is not enabled");
            $options['max_retries'] = 0;
        }
        $ssl    = ($parsed['scheme'] ?? '') === 'https';
        $port   = $parsed['port'] ?? ($ssl ? 443 : 80);
        $client = new \Swoole\Coroutine\Http\Client($parsed['host'], intval($port), $ssl);
        try {
            //内置默认：timeout -1 为不超时；连接阶段另限 5 秒（与 curl、连接池一致；连不上时请求尚未发出）。
            $settings = ['timeout' => $timeout, 'connect_timeout' => self::DEFAULT_CONNECT_TIMEOUT];
            if ($ssl) $settings += ['ssl_verify_peer' => true, 'ssl_allow_self_signed' => false, 'ssl_host_name' => $parsed['host']];
            //优先级：调用参数 > http_client.transport.hosts[域名] > http_client.transport.default > 内置默认
            $client->set(array_diff_key(
                array_replace($settings, self::transportFor($parsed['host']), $options),
                self::OWN_TRANSPORT_KEYS
            ));
            [$data, $header] = self::prepareRequest($parsed['host'], $method, $data, $header);
            $client->setHeaders($header);

            $path = ($parsed['path'] ?? '/') . (isset($parsed['query']) ? '?' . $parsed['query'] : '');
            if ($method == 'POST') {
                $ok = $client->post($path, $data);
            } elseif (in_array($method, ['PUT', 'DELETE', 'PATCH'], true)) {
                $client->setMethod($method);
                // Swoole 6.3 起 setData(null) 会抛 TypeError，null 按空正文发送。
                $client->setData($data ?? '');
                $ok = $client->execute($path);
            } else {
                $query = self::buildQuery($data);
                if ($query !== '') {
                    $path .= (isset($parsed['query']) ? '&' : '?') . $query;
                }
                $ok = $client->get($path);
            }

            $httpCode = $client->getStatusCode();
            //失败:请求方法返回 false 或 statusCode<0(网络层失败) → 回带 errCode/errMsg 供上层重试/降级/告警
            if ($ok === false || $httpCode < 0) {
                Logger::stdoutLog()->warning(
                    "HttpClient coRequest failed [{$method} {$parsed['host']}]: status={$httpCode} errCode={$client->errCode} errMsg={$client->errMsg}"
                );
                return [
                    'statusCode' => $httpCode,
                    'headers'    => [],
                    'body'       => '',
                    'errCode'    => $client->errCode,
                    'errMsg'     => $client->errMsg,
                ];
            }
            return [
                'statusCode' => $httpCode,
                'headers'    => $client->getHeaders() ?: [],
                'body'       => $client->getBody(),
                'errCode'    => 0,
                'errMsg'     => '',
            ];
        } finally {
            //无论成功/失败/异常，保证释放底层连接，杜绝 fd 泄漏
            $client->close();
        }
    }

    /**
     * 原生curl发送请求。
     * 返回 ['statusCode','headers','body','errCode','errMsg']：成功 errCode=0；失败 errCode 为 curl_errno、errMsg 为 curl_error。
     * @param string $url
     * @param string|array|object|null|false $data 请求体或 GET query 参数
     * @param string $method
     * @param array $header
     * @param int $timeout 秒；<=0 表示不设超时
     * @param array $options 传输参数(Swoole 协程客户端 set() 的选项名,如 ssl_ecdh_curve、connect_timeout),优先于 http_client.transport 配置;curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile 及客户端证书内容 ssl_cert_blob、ssl_key_blob;另有 client(co/curl)、http_version(仅 curl,默认 1.1;2 可能自动重发,不能用于扣款、退款、转账)
     * @return array{statusCode:int,headers:array,body:string,errCode:int,errMsg:string}
     */
    public static function curlRequest(string $url, $data, $method = 'POST', array $header = [], $timeout = self::DEFAULT_TIMEOUT, bool $verify = true, array $options = [])
    {
        $parsedUrl = parse_url($url);
        if (!is_array($parsedUrl) || empty($parsedUrl['host'])) {
            throw new \InvalidArgumentException("Invalid URL: {$url}");
        }

        $ch = curl_init();
        try {
            curl_setopt($ch, CURLOPT_ENCODING, 'gzip,deflate');//文档解码
            //----连接设置----
            curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);//强制获取一个新的连接，替代缓存中的连接
            curl_setopt($ch, CURLOPT_FORBID_REUSE, true);//在完成交互以后强迫断开连接，不能重用。
            curl_setopt($ch, CURLOPT_AUTOREFERER, true); //自动设置Referer
            //默认使用IPV4模式
            curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);

            //----设置超时----
            curl_setopt($ch, CURLOPT_NOSIGNAL, true);//禁用信号机制
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::DEFAULT_CONNECT_TIMEOUT);
            //从服务器接收缓冲完成前需要等待多长时间
            if ($timeout > 0) {
                //用毫秒:CURLOPT_TIMEOUT 只收整数秒,0.5 会被截成 0(不限时)
                curl_setopt($ch, CURLOPT_TIMEOUT_MS, (int) ceil($timeout * 1000));
            }

            //----HTTPS----
            $ssl = ($parsedUrl['scheme'] ?? '') === 'https';
            if ($ssl) {
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $verify);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $verify ? 2 : 0);
            }

            //----传输参数(与协程客户端同一份配置,只映射 curl 有对应项的键;证书校验仍由 $verify 决定)----
            $transport = array_replace(self::transportFor($parsedUrl['host']), $options);
            if (isset($transport['connect_timeout']) && $transport['connect_timeout'] > 0) {
                curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, (int) round($transport['connect_timeout'] * 1000));
            }
            self::setHttpVersion($ch, $transport['http_version'] ?? '1.1', $parsedUrl['host']);
            if ($ssl && !empty($transport['ssl_ecdh_curve'])) {
                curl_setopt($ch, CURLOPT_SSL_EC_CURVES, (string) $transport['ssl_ecdh_curve']);
            }
            if ($ssl && !empty($transport['ssl_cafile'])) {
                curl_setopt($ch, CURLOPT_CAINFO, (string) $transport['ssl_cafile']);
            }
            //客户端证书与私钥(内容而非文件路径,不落盘;仅 curl 路径支持)
            if ($ssl && !empty($transport['ssl_cert_blob'])) {
                curl_setopt($ch, CURLOPT_SSLCERT_BLOB, (string) $transport['ssl_cert_blob']);
            }
            if ($ssl && !empty($transport['ssl_key_blob'])) {
                curl_setopt($ch, CURLOPT_SSLKEY_BLOB, (string) $transport['ssl_key_blob']);
            }
            //-----HEADER-----
            //头包含在输出中
            curl_setopt($ch, CURLOPT_HEADER, true);
            //请求发送头
            [$data, $header] = self::prepareRequest($parsedUrl['host'], $method, $data, $header);
            array_walk(
                $header,
                function (&$val, $key) {
                    $val = $key . ": " . $val;
                }
            );
            curl_setopt($ch, CURLOPT_HTTPHEADER, $header);

            //-----返回结果-----
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);//不直接输出，返回的内容作为变量储存；curl_exec($ch)获取输出

            if ($method == 'POST') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            } elseif ($method == 'PUT') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "PUT");
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            } elseif ($method == 'DELETE') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "DELETE");
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            } elseif ($method == 'PATCH') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "PATCH");
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            } else {
                $url = explode('#', $url, 2)[0];
                $query = self::buildQuery($data);
                if ($query !== '') {
                    if (isset($parsedUrl['query'])) {
                        $url .= '&' . $query;
                    } else {
                        $url .= '?' . $query;
                    }
                }
            }

            //----请求地址----
            curl_setopt($ch, CURLOPT_URL, $url);

            $result   = curl_exec($ch);//执行请求，返回输出结果
            $errno    = curl_errno($ch);
            $errmsg   = $errno ? curl_error($ch) : '';
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE); // 获取 HTTP 状态码

            //失败:curl 报错(连接失败/超时/DNS 等) → 回带 errCode/errMsg 供上层重试/降级/告警
            if ($errno !== 0) {
                Logger::stdoutLog()->warning(
                    "HttpClient curlRequest failed [{$method} {$parsedUrl['host']}]: status={$httpCode} errno={$errno} err={$errmsg}"
                );
                return [
                    'statusCode' => $httpCode,
                    'headers'    => [],
                    'body'       => '',
                    'errCode'    => $errno,
                    'errMsg'     => $errmsg,
                ];
            }

            $headers = [];
            $body    = '';
            if (is_string($result)) {
                $headerSize   = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
                $headerString = substr($result, 0, $headerSize);
                $body         = substr($result, $headerSize);

                // 将头部字符串转为数组
                $headersArray = explode("\r\n", $headerString);

                foreach ($headersArray as $headerLine) {
                    if (strpos($headerLine, ':') !== false) {
                        list($key, $value) = explode(':', $headerLine, 2);
                        $headers[strtolower(trim($key))] = trim($value);
                    }
                }
            }

            return [
                'statusCode' => $httpCode,
                'headers'    => $headers,
                'body'       => $body,
                'errCode'    => 0,
                'errMsg'     => '',
            ];
        } finally {
            //无论成功/失败/异常，保证释放 curl 句柄
            curl_close($ch);
        }
    }

    /**
     * 默认固定 HTTP/1.1:走 HTTP/2 时,对端返回 REFUSED_STREAM / HTTP_1_1_REQUIRED 会让 libcurl 在内部自动重发请求(含 POST),
     * 调用方无从得知。http_version=2 只用于可重复的查询类接口。
     */
    private static function setHttpVersion(\CurlHandle|\Swoole\Curl\Handler $ch, mixed $version, string $host): void
    {
        $version = is_scalar($version) ? (string) $version : '';
        if ($version !== '1.1' && $version !== '2') {
            Logger::stdoutLog()->warning("HttpClient invalid http_version [{$host}], using 1.1");
        }
        //2TLS:仅 HTTPS 协商 HTTP/2,对端不支持时用 1.1
        if (!curl_setopt($ch, CURLOPT_HTTP_VERSION, $version === '2' ? CURL_HTTP_VERSION_2TLS : CURL_HTTP_VERSION_1_1)) {
            throw new \RuntimeException('Failed to set HTTP version');
        }
    }

    /** 协程 curl 是否可用;不可用时 curl 会阻塞整个进程 */
    private static function coroutineCurlEnabled(): bool
    {
        return function_exists('curl_init')
            && (SWOOLE_HOOK_ALL & SWOOLE_HOOK_NATIVE_CURL) !== 0
            && (\Swoole\Runtime::getHookFlags() & SWOOLE_HOOK_NATIVE_CURL) !== 0;
    }

    /**
     * 读取 http_client.transport 配置:['default' => [...], 'hosts' => ['域名' => [...]]]。
     * 键为 Swoole 协程 HTTP 客户端 set() 的选项名(如 ssl_ecdh_curve、connect_timeout),另有本类自己的 client、http_version。
     * 域名含点,不能用 config('http_client.transport.hosts.域名') 的点路径读取,这里整体取数组再按小写域名索引。
     * @return array{default: array, hosts: array<string, array>}
     */
    private static function transportConfig(): array
    {
        $conf  = self::optionalConfig('http_client.transport', []);
        $conf  = is_array($conf) ? $conf : [];
        $hosts = [];
        foreach ((array) ($conf['hosts'] ?? []) as $host => $item) {
            if (is_array($item)) {
                $hosts[strtolower((string) $host)] = $item;
            }
        }
        return ['default' => is_array($conf['default'] ?? null) ? $conf['default'] : [], 'hosts' => $hosts];
    }

    /** 某个域名的传输参数(default 与 hosts[域名] 合并) */
    private static function transportFor(string $host): array
    {
        $conf = self::transportConfig();
        return array_replace($conf['default'], $conf['hosts'][strtolower($host)] ?? []);
    }

    /**
     * 构造 GET query 字符串。
     * 注意:不能用 truthy 判断,$data 为 0/'0' 时应保留;null/false/空串表示不追加 query。
     * @param string|array|object|null|false $data
     * @return string
     */
    private static function buildQuery($data): string
    {
        if (is_array($data) || is_object($data)) {
            return http_build_query($data);
        }
        if ($data === null || $data === false || $data === '') {
            return '';
        }
        return (string)$data;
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
