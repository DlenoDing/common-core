<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Websocket\Support;

use Dleno\CommonCore\Tools\Client;
use Dleno\CommonCore\Tools\Output\ApiOutLog;
use Hyperf\HttpServer\Response;
use Hyperf\Context\ApplicationContext;
use Hyperf\Context\Context;
use Hyperf\Coroutine\Coroutine;
use Dleno\CommonCore\Conf\RequestConf;
use Dleno\CommonCore\Tools\Logger;
use Dleno\CommonCore\Tools\Server;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use function Hyperf\Config\config;

class WsOutLog
{
    /**
     * 输出接口日志
     * @param $result
     */
    public static function writeLog($result, $channel = null)
    {
        if ($result instanceof ResponseInterface) {
            /** @var Response $result */
            $result = $result->getBody()
                             ->getContents();
        }
        //协程内执行
        Coroutine::create(
            function () use ($result, $channel) {
                $result  = is_array($result) ? array_to_json($result) : $result;
                $result  = str_replace(PHP_EOL, '\n', $result);
                $result  = str_replace("\r", '', $result);
                $request = ApplicationContext::getContainer()
                                             ->get(ServerRequestInterface::class);

                $post                    = $request->getParsedBody();
                $headers                 = $request->getHeaders();
                $reqId                   = Context::get(RequestConf::REQUEST_REQ_ID, '0');
                $headers['Client-ReqId'] = $reqId;

                $headers = ApiOutLog::filterLogHeaders($headers, ['Client-ReqId']);

                $server = config('app_name') . '(' . Server::getIpAddr() . ')';
                //用 has() 判定是否走过消息路由(decode 设过 reqId):合法 reqId 可为 '0'/0,不能用真值判断。
                $service = null;
                if (Context::has(RequestConf::REQUEST_REQ_ID)) {
                    $mca = Server::getRouteMca();
                    if (isset($mca['module'], $mca['ctrl'], $mca['action']) && is_array($mca['module']) && !empty($mca['module'])) {
                        $service = join('\\', $mca['module']) . '\\' . $mca['ctrl'] . '->' . $mca['action'];
                    }
                }
                if ($service === null) {
                    $service = method_exists($request, 'path') ? $request->path() : $request->getUri()->getPath();
                }

                $channel  = $channel ?? Logger::API_CHANNEL_RESPONSE;
                $clientIp = Client::getIP();
                Logger::apiLog($channel)
                      ->info(
                          sprintf(
                              'Server::%s||Ip::%s||Url::%s||Header::%s||Post::%s||Response::%s',
                              $server,
                              $clientIp,
                              $service,
                              array_to_json($headers),
                              array_to_json($post),
                              $result
                          ),
                          Server::runData()
                      );
            }
        );
    }
}
