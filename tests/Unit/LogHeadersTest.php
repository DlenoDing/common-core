<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Tools\Output\ApiOutLog;

/**
 * 输出日志记录的请求头由 app.log_headers 决定，与跨域 Allow-Headers（cors.allow_headers）无关；旧键 app.ac_allow_headers 不再读取。
 */
class LogHeadersTest extends TestCase
{
    private const HEADERS = [
        'Client-Version' => ['1.0'],
        'Client-New'     => ['n'],
        'Client-Old'     => ['o'],
        'Client-Token'   => ['t'],
        'X-Multi'        => ['a', 'b'],
    ];

    public function testLogHeadersAreIndependentOfCors(): void
    {
        $this->setConfig('app.filter_headers', ['Client-Token']);
        //旧键不读：没配 app.log_headers 时不记任何头
        $this->setConfig('app.ac_allow_headers', ['Client-Version', 'Client-Old', 'Client-Token']);
        $this->assertSame([], ApiOutLog::filterLogHeaders(self::HEADERS));
        //跨域配置不影响日志
        $this->setConfig('app.log_headers', ['Client-Version', 'Client-New', 'Client-Token', 'x-multi']);
        $this->setConfig('cors', ['allow_headers' => ['Client-Old']]);
        $this->assertSame(['client-version' => '1.0', 'client-new' => 'n', 'x-multi' => 'a; b'], ApiOutLog::filterLogHeaders(self::HEADERS));
        //WS 额外记录 Client-ReqId
        $this->assertSame('7', ApiOutLog::filterLogHeaders(['Client-ReqId' => '7'], ['Client-ReqId'])['client-reqid']);
    }

    public function testDefaultFilterDropsSensitiveHeaders(): void
    {
        $this->setConfig('app.log_headers', ['Client-Key', 'Client-Sign', 'Client-Version']);
        $this->assertSame(['client-version' => '1.0'], ApiOutLog::filterLogHeaders(['Client-Key' => ['k'], 'Client-Sign' => ['s'], 'Client-Version' => ['1.0']]));
    }
}
