<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Middleware\Http;

use Dleno\CommonCore\Conf\GlobalConf;
use Dleno\CommonCore\Conf\RcodeConf;
use Dleno\CommonCore\Exception\Http\HttpException;
use Dleno\CommonCore\Tools\ApiServer;
use Dleno\CommonCore\Tools\Check\CheckVal;
use Psr\Http\Message\ServerRequestInterface;

use function Hyperf\Config\config;

/**
 * 模块前置中间件的包内默认实现：为 AbstractModuleBeforeMiddleware 的钩子契约提供默认实现。
 *
 * ConfigProvider 默认把 AbstractModuleBeforeMiddleware 绑定到本类，作为「业务未接管时」的安全默认：
 * 签名/数据解密按 config 开关执行，checkAuth 为 no-op（不鉴权放行），checkReplay 放行，sign* 读 config('app.sign_*')。
 *
 * 业务接管：写一个【继承本类】的子类，只覆写需要的钩子（其余走本类默认），
 * 并在 app config/autoload/dependencies.php 把 AbstractModuleBeforeMiddleware 绑定到自己的子类即可（覆盖本默认）。
 */
class DefaultModuleBeforeMiddleware extends AbstractModuleBeforeMiddleware
{
    /**
     * 默认登录校验：no-op（不鉴权放行）。业务覆写实现实际校验。
     */
    protected function checkAuth(ServerRequestInterface $request)
    {
    }

    /**
     * 默认防重放：放行（不拦截）。业务覆写返回 false 即判定为重放（典型用 Client-Sign 做 Redis SET NX 占位）。
     */
    protected function checkReplay(ServerRequestInterface $request): bool
    {
        return true;
    }

    /**
     * 签名前缀（读 config('app.sign_prefix')；包内不设业务默认值，仅以空串兜底避免漏配出错，默认值由业务配置提供）。
     */
    protected function signPrefix(): string
    {
        return (string) config('app.sign_prefix', '');
    }

    /**
     * 签名密钥（默认读 config('app.sign_key')）。
     */
    protected function signKey(): string
    {
        return (string) config('app.sign_key', '');
    }

    /**
     * 签名允许的时间偏移量（秒，默认读 config('app.sign_expire')）。
     */
    protected function signExpire(): int
    {
        return (int) config('app.sign_expire', 300);
    }

    /**
     * 默认解密开关：config('app.api_data_crypt') 开启且未命中加密白名单。
     */
    protected function isDataCryptEnabled($whiteVal): bool
    {
        return (bool) config('app.api_data_crypt') && !CheckVal::checkInStatus(GlobalConf::WHITE_TYPE_ENCRYPT, $whiteVal);
    }

    /**
     * 默认 AES key：Client-Key 头经 crypt.rsa.private_key 解出。
     * @return string|false
     */
    protected function clientAesKey()
    {
        return ApiServer::getClientAesKey();
    }

    /**
     * 默认失败处理：任何失败都拒绝（400 Bad Request）。
     */
    protected function onDecryptFailure(string $reason, bool $isCheck): void
    {
        throw new HttpException('Bad Request', RcodeConf::ERROR_BAD);
    }
}
