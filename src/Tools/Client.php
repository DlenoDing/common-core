<?php

namespace Dleno\CommonCore\Tools;

use Dleno\CommonCore\Conf\RpcContextConf;
use Hyperf\Context\Context;

use function Hyperf\Config\config;

class Client
{
    //InitMiddleware 用本次 HTTP 请求算出客户端 IP 并写入 RPC 上下文后，在协程上下文里做的标记
    const HTTP_IP_CONTEXT = 'dleno.client_ip.from_http';

    //Cloudflare、CloudFront 回源节点地址段
    private const CDN_EDGES = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
        '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32',
        '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        '13.124.199.0/24', '130.176.0.0/18', '130.176.128.0/21', '130.176.136.0/23', '130.176.140.0/22', '130.176.144.0/20',
        '130.176.160.0/19', '130.176.192.0/19', '130.176.64.0/21', '130.176.72.0/22', '130.176.76.0/24', '130.176.78.0/23',
        '130.176.80.0/22', '130.176.86.0/23', '130.176.88.0/21', '130.176.96.0/19', '15.158.0.0/16', '18.68.0.0/16',
        '204.246.166.0/24', '205.251.218.0/24', '24.110.128.0/17', '3.172.0.0/18', '3.172.64.0/18', '3.29.57.0/26',
        '51.74.20.0/24', '51.74.21.0/24', '51.74.22.0/24', '52.46.0.0/18', '52.82.128.0/23', '52.82.134.0/23',
        '54.182.128.0/20', '54.182.144.0/21', '54.182.154.0/23', '54.182.156.0/22', '54.182.160.0/21', '54.182.172.0/22',
        '54.182.176.0/21', '54.182.184.0/22', '54.182.188.0/23', '54.182.224.0/21', '54.182.240.0/21', '54.182.248.0/22',
        '54.239.134.0/23', '54.239.170.0/23', '54.239.204.0/22', '54.239.208.0/21', '64.252.128.0/18', '64.252.64.0/18',
        '70.132.0.0/18', '2001:3fc6:3c::/47', '2001:3fc6:4::/48', '2001:3fc6:5::/48', '2406:da10:847f:a100::/56', '2406:da11:438:2300::/56',
        '2406:da12:4b:c200::/56', '2406:da12:8b2e:9c00::/56', '2406:da14:17bd:2f00::/56', '2406:da14:80bb:ea00::/56', '2406:da16:c01:c200::/56', '2406:da18:9fa:1b00::/56',
        '2406:da19:e19:4a00::/56', '2406:da1a:6df:6c00::/56', '2406:da1b:e7c:ad00::/56', '2406:da1c:787:2b00::/56', '2406:da1c:8d8c:4600::/56', '2406:da1e:705:1600::/56',
        '2406:da1f:396:9100::/56', '2600:1f11:e79:a800::/56', '2600:1f13:417:4d00::/56', '2600:1f16:1923:3000::/56', '2600:1f17:4356:f100::/56', '2600:1f18:7530:7200::/56',
        '2600:1f1a:4568:b500::/56', '2600:1f1c:da:600::/56', '2600:1f1e:a7:2300::/56', '2600:9000:1000::/36', '2600:9000:5200::/40', '2600:9000:6000::/36',
        '2a05:d011:531:1800::/56', '2a05:d012:581:b400::/56', '2a05:d014:1362:b000::/56', '2a05:d016:9ed:de00::/56', '2a05:d018:1a3a:2d00::/56', '2a05:d019:80b:e300::/56',
        '2a05:d01a:8a9:be00::/56', '2a05:d01c:343:c300::/56', '2a05:d025:e59:fb00::/56',
    ];

    /**
     * 真实客户端 IP。
     * 内部 RPC 传入的客户端 IP 优先；否则把 X-Forwarded-For 各项加上 TCP 对端地址，从右往左看，
     * 跳过内网/保留地址和 Cloudflare、CloudFront 回源节点地址，第一个剩下的就是访客。
     * 前置代理（ALB/SLB、CDN）都以追加方式写入，客户端自己写进请求头的内容都在它左边，不会被采用；
     * Client-Ip、RemoteIp、CF-Connecting-IP 等请求头不采用。
     * 前置 Rancher 负载均衡需配置 option forwardfor header X-Forwarded-AAA，避免追加第二行 X-Forwarded-For
     * （Swoole 对重复请求头只保留最后一行）。
     * CDN 地址段：https://www.cloudflare.com/ips-v4 + ips-v6，
     * https://ip-ranges.amazonaws.com/ip-ranges.json 的 CLOUDFRONT_ORIGIN_FACING（2026-11-15 拉取）。
     * 追加跳过的代理地址段（格式同 CDN_EDGES：CIDR，单个 IP 可不带前缀长度）有两处来源：
     * config('app.client_ip_proxies')（InitMiddleware 计算时也会用到）和 $proxies 参数。
     * 带自定义参数调用时，若 RPC 上下文里的 IP 是本次 HTTP 请求按默认参数算出的，则按参数重新计算；
     * 上游服务经 RPC 传入的客户端 IP 照常采用。
     * @param array|null $proxies 追加的代理地址段
     * @param bool $useConfig 是否使用 config('app.client_ip_proxies')
     * @return string
     */
    public static function getIP(?array $proxies = null, bool $useConfig = true)
    {
        $ip         = rpc_context_get(RpcContextConf::CLIENT_IP, '');
        $defaultArg = empty($proxies) && $useConfig;
        if (!empty($ip) && ($defaultArg || !Context::get(self::HTTP_IP_CONTEXT))) {
            return $ip;
        }
        $proxies = array_merge($useConfig ? (array)config('app.client_ip_proxies', []) : [], $proxies ?: []);
        $remoteAddr = trim((string)get_server_val('Remote_Addr', ''));
        $chain      = array_values(array_filter(array_map('trim', explode(',', (string)get_header_val('X-Forwarded-For', ''))), 'strlen'));
        if ($remoteAddr !== '') {
            $chain[] = $remoteAddr;
        }
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            if (filter_var($chain[$i], FILTER_VALIDATE_IP) === false) {
                break;
            }
            if (!self::isProxy($chain[$i], $proxies)) {
                return $chain[$i];
            }
        }
        return filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false ? $remoteAddr : '';
    }

    //内网/保留地址和 CDN 回源节点地址都是代理跳点，不是访客
    private static function isProxy(string $ip, array $proxies = []): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return true;
        }
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return true;
        }
        foreach (array_merge(self::CDN_EDGES, $proxies) as $cidr) {
            [$net, $bits] = array_pad(explode('/', trim((string)$cidr), 2), 2, null);
            $netBin = @inet_pton($net);
            if ($netBin === false || strlen($netBin) !== strlen($bin) || ($bits !== null && !preg_match('/^\d+$/', $bits))) {
                continue;
            }
            $bits = $bits === null ? strlen($netBin) * 8 : (int)$bits;
            if ($bits < 0 || $bits > strlen($netBin) * 8) {
                continue;
            }
            $bytes = intdiv($bits, 8);
            if (substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0 || ((ord($bin[$bytes]) ^ ord($netBin[$bytes])) & (0xFF << (8 - $rest)) & 0xFF) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * 阿里云 SLB RemoteIp 过滤:空值/unknown/阿里云保留段返回 false。
     * @param string $ip
     * @return bool
     */
    public static function checkIpByAli($ip)
    {
        if (empty($ip) || strcasecmp($ip, 'unknown') == 0) {
            return false;
        }
        //排除阿里云保留IP
        return preg_match("/^(100\\.64|100\\.251)\\./i", $ip) ? false : true;
    }

    /**
     * 判断是否为合法公网 IP。私网、保留地址、unknown、非法格式均返回 false。
     * @param string $ip
     * @return bool
     */
    public static function checkIp($ip)
    {
        if (empty($ip) || strcasecmp($ip, 'unknown') == 0) {
            return false;
        }
        //「公网客户端 IP」才返回 true,用于从 X-Forwarded-For 链里跳过内网代理地址。
        //改用 filter_var 同时:① 校验是合法 IP;② 排除私网(10/8、172.16/12、192.168/16、IPv6 fc00::/7);
        //③ 排除保留(0/8、127/8 回环、169.254/16 链路本地、240/4、IPv6 ::1 等)。
        //原正则只字面匹配 `172.16.`,漏掉 172.17–172.31(/12 其余段,含 Docker 默认 172.17.x 等),
        //且不校验格式(非法 IP 串会被误判为公网)。CGNAT 100.64/10 不在排除内,与 checkIpByAli 分工不变。
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * 获取客户端设备号
     */
    public static function getDevice()
    {
        $device = rpc_context_get(RpcContextConf::CLIENT_DEVICE, '');
        if (empty($device)) {
            $device = get_header_val('Client-Device', '');
        }
        return $device;
    }

    /**
     * 获取语言
     */
    public static function getLang()
    {
        //优先取RPC请求传递的值
        $language = rpc_context_get(RpcContextConf::LANGUAGE, '');
        if (empty($language)) {
            $languageKey = 'Client-Language';
            //优先取header
            $language = get_header_val($languageKey, '');
            //再取get参数
            if (empty($language)) {
                $language = get_query_val($languageKey, '');
            }
            //都没有则取客户端的可接收语言
            if (empty($language)) {
                $language = get_header_val('Accept-Language', '');
                $language = explode(';', $language);
                $language = explode(',', $language[0]);
                $language = str_replace('-', '_', $language[0]);
            }
            if (empty($language)) {
                $language = config('translation.locale');
            }
            if (in_array(strtolower($language), ['zh'])) {
                $language = 'zh_CN';
            }
        }

        return $language;
    }

    /**
     * 获取时区
     */
    public static function getTimezone()
    {
        //优先取RPC请求传递的值
        $timezone = rpc_context_get(RpcContextConf::TIMEZONE, '');
        if (empty($timezone)) {
            $timezoneKey = 'Client-Timezone';
            //优先取header
            $timezone = get_header_val($timezoneKey, '');
            //再取get参数
            if (empty($timezone)) {
                $timezone = get_query_val($timezoneKey, '');
            }
            if (empty($timezone)) {
                $timezone = config('app.default_time_zone', 'UTC');
            }
        }

        return $timezone;
    }
}
