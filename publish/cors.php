<?php

declare(strict_types=1);

/**
 * 跨域响应头配置（common-core InitMiddleware）。
 * 本文件不存在时等于 reflect 模式的默认行为；只需要改其中几项时可只保留这几项。
 * 列表项为空时按各项说明的缺省处理。
 * 日志记录哪些请求头不在这里配置，见 app.log_headers / app.filter_headers。
 */
return [
    //reflect：请求带合法 Origin 且通过 allow_origins 白名单时回显该 Origin，并带 Vary: Origin；
    //static：不看请求 Origin，先清掉已有的 Vary 与跨域头，再固定写入 allow_origin。
    'mode'                   => 'reflect',
    //reflect 模式的来源白名单（如 ['https://a.example.com']）；为空或含 '*' 时回显任意合法 http(s) 源
    'allow_origins'          => [],
    //static 模式下的 Access-Control-Allow-Origin
    'allow_origin'           => '*',
    //是否输出 Access-Control-Allow-Credentials: true
    'allow_credentials'      => true,
    //静态 Allow-Methods；为空时按路由表探测当前路径实际允许的方法
    'allow_methods'          => [],
    //Access-Control-Allow-Headers；为空时只有 Content-Type
    'allow_headers'          => [],
    'max_age'                => 3600,
    //OPTIONS 预检的响应状态码
    'options_status'         => 204,
    //OPTIONS 预检时是否把带状态码的响应写回 Context
    'options_update_context' => false,
];
