<?php

declare(strict_types=1);

/**
 * HttpClient 配置（common-core Tools\Http\HttpClient）。本文件不存在时全部按代码默认值运行。
 */
return [
    //传输参数：键为 Swoole 协程 HTTP 客户端 set() 的选项名。
    //优先级：调用参数 $options > hosts[域名] > 连接池 transport > default > 内置默认
    //(连接池的超时、ssl_host_name 等按请求强制，不能在这里覆盖；curl 路径只映射 connect_timeout、ssl_ecdh_curve、ssl_cafile)。
    'transport' => [
        'default' => [],
        'hosts'   => [
            //例：OpenSSL 3.5 默认带抗量子密钥交换组，握手首包约 1.5 KB，个别对端会重置连接时限定为传统组
            //'example.com' => ['ssl_ecdh_curve' => 'X25519:P-256:P-384'],
            //例：域名解析出多个 IP、其中有的连不上时，改用协程 curl，由 libcurl 自动换 IP（请求只发一次）
            //'example.com' => ['client' => 'curl'],
            //例：curl 默认用 HTTP/1.1；'http_version' => '2' 会让 libcurl 可能自动重发 POST，不能用于扣款、退款、转账等接口
            //'query.example.com' => ['client' => 'curl', 'http_version' => '2'],
        ],
    ],
    //连接池（*Pooled / postInternal）：min_connections、connect_timeout、max_idle_time、heartbeat、max_lifetime、
    //health_targets、transport 等，详见 README「HttpClient 连接池」。
    //'driver_pool'   => [],
    //'internal_pool' => [],
];
