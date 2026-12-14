<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Aspect;

use Dleno\CommonCore\Conf\GlobalConf;
use Dleno\CommonCore\Conf\RcodeConf;
use Dleno\CommonCore\Conf\RequestConf;
use Dleno\CommonCore\Tools\ApiServer;
use Dleno\CommonCore\Tools\Check\CheckVal;
use Dleno\CommonCore\Tools\Crypt\OpenSslCrypt;
use Dleno\CommonCore\Tools\Logger;
use Dleno\CommonCore\Tools\OutPut;
use Dleno\CommonCore\Tools\Output\ApiOutLog;
use Dleno\CommonCore\Tools\Server;
use Hyperf\Context\Context;
use Hyperf\Di\Annotation\Aspect;
use Hyperf\Di\Aop\AbstractAspect;
use Hyperf\Di\Aop\ProceedingJoinPoint;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Hyperf\HttpServer\Response;
use Psr\Http\Message\ResponseInterface;

use function Hyperf\Config\config;

/**
 * HTTP 接口输出切面。
 *
 * 切入 HTTP Controller 和异常日志注解方法，统一写响应日志，并在开启 API_DATA_CRYPT 时加密响应体。
 * 通过 common-core 的注解扫描自动注册，业务项目只需要提供 app 配置项和前置鉴权切面。
 */
#[Aspect]
class ApiOutputAspect extends AbstractAspect
{
    /**
     * 按类名切入的目标列表；当前使用 annotations 方式匹配 HTTP Controller。
     *
     * @var string[]
     */
    public array $classes = [];

    /**
     * 按注解切入的目标列表。
     *
     * @var string[]
     */
    public array $annotations = [
        \Hyperf\HttpServer\Annotation\AutoController::class,
        \Hyperf\HttpServer\Annotation\Controller::class,
        \Dleno\CommonCore\Annotation\ExceptionHandlerLog::class,
    ];

    /** 加密失败原因：取 AES key 时抛出异常 */
    public const ENCRYPT_KEY_ERROR = 'key_error';

    /** 加密失败原因：取不到 AES key（outputAesKey() 返回 false） */
    public const ENCRYPT_KEY_MISSING = 'key_missing';

    /**
     * 取密钥抛出的异常（Context 键）：默认 onEncryptFailure 用它记日志，覆写的项目可按需读取。
     */
    public const CTX_ENCRYPT_ERROR = 'commonCore.apiOutput.encryptError';

    /** 加密失败原因：AES 加密返回 false */
    public const ENCRYPT_FAILED = 'encrypt_failed';

    /**
     * 执行 HTTP 响应日志和响应加密。
     *
     * 流程固定，差异点交给 protected 钩子（默认 = 读 config）；项目经 dependencies.php 把本切面绑定到子类，只覆写差异：
     *   - shouldWriteLog($pjp)：是否写响应日志（默认写）；
     *   - shouldEncryptOutput()：是否加密（默认 config('app.api_data_crypt') 且非 debug、未命中加密白名单）；
     *   - outputAesKey()：AES key（默认 ApiServer::getClientAesKey()；只有返回 false 算取不到，空串照常加密）；
     *     算法读 config('crypt.aes.cipher')，缺省 AES-256-CBC；
     *   - onEncryptFailure($result, $reason)：失败时的输出（默认 Encrypt Error）。
     *
     * @param ProceedingJoinPoint $proceedingJoinPoint AOP 连接点
     * @return mixed
     */
    public function process(ProceedingJoinPoint $proceedingJoinPoint)
    {
        $result = $proceedingJoinPoint->process();

        if (!Context::get(RequestConf::IN_HTTP_SERVER)) {
            return $result;
        }
        if ($this->shouldWriteLog($proceedingJoinPoint)) {
            ApiOutLog::writeLog($proceedingJoinPoint, $result);
        }
        if (!$this->shouldEncryptOutput()) {
            return $result;
        }
        try {
            $aesKey = $this->outputAesKey();
        } catch (\Throwable $e) {
            Context::set(self::CTX_ENCRYPT_ERROR, $e);
            return $this->onEncryptFailure($result, self::ENCRYPT_KEY_ERROR);
        }
        if ($aesKey === false) {
            return $this->onEncryptFailure($result, self::ENCRYPT_KEY_MISSING);
        }
        if ($result instanceof ResponseInterface) {
            /** @var Response $result */
            $output = OpenSslCrypt::encrypt($result->getBody()->getContents(), (string) $aesKey, $this->outputCipher());
            if ($output === false) {
                return $this->onEncryptFailure($result, self::ENCRYPT_FAILED);
            }
            return $result->withBody(new SwooleStream($output));
        }
        $output = OpenSslCrypt::encrypt($result, (string) $aesKey, $this->outputCipher());
        if ($output === false) {
            return $this->onEncryptFailure($result, self::ENCRYPT_FAILED);
        }
        return $output;
    }

    /**
     * 是否写响应日志（默认写）。项目可按控制器类名等排除（如另有切面负责的内部接口）。
     */
    protected function shouldWriteLog(ProceedingJoinPoint $proceedingJoinPoint): bool
    {
        return true;
    }

    /**
     * 是否加密本次响应（默认：config('app.api_data_crypt') 开启，且不是非正式环境带 Client-Debug，且未命中加密白名单）。
     * 项目按应用配置决定时，查配置失败应在这里自行兜底（本方法也会在异常处理链里被调用）。
     */
    protected function shouldEncryptOutput(): bool
    {
        if (!config('app.api_data_crypt')) {
            return false;
        }
        return !((!Server::isProd() && get_header_val('Client-Debug'))
            || CheckVal::checkInStatus(GlobalConf::WHITE_TYPE_ENCRYPT, ApiServer::getRouteVal()));
    }

    /**
     * 本次响应的 AES key（默认 ApiServer::getClientAesKey()）。返回 false 视为取不到；抛异常按 key_error 处理。
     * @return string|false
     */
    protected function outputAesKey()
    {
        return ApiServer::getClientAesKey();
    }

    /**
     * 响应 AES 算法：config('crypt.aes.cipher')，缺省 AES-256-CBC（与请求解密一致）。
     */
    protected function outputCipher(): string
    {
        $cipher = config('crypt.aes.cipher');
        return is_string($cipher) && $cipher !== '' ? $cipher : OpenSslCrypt::AES_256_CBC;
    }

    /**
     * 加密失败时的输出（默认：取密钥抛异常或取不到密钥时记 ENCRYPT 警告日志，再输出错误 JSON「Encrypt Error」，状态码不变）。
     * 覆写后不再记这条日志；需要时从 Context::get(self::CTX_ENCRYPT_ERROR) 取异常。
     * @param mixed $result 原始输出（ResponseInterface 或字符串）
     * @param string $reason self::ENCRYPT_* 之一
     * @return mixed
     */
    protected function onEncryptFailure($result, string $reason)
    {
        $e = Context::get(self::CTX_ENCRYPT_ERROR);
        if ($reason === self::ENCRYPT_KEY_ERROR && $e instanceof \Throwable) {
            Logger::systemLog('ENCRYPT')->warning($e->getMessage());
        } elseif ($reason === self::ENCRYPT_KEY_MISSING) {
            Logger::systemLog('ENCRYPT')->warning('client aes key unavailable');
        }
        $output = OutPut::outJsonToError('Encrypt Error', RcodeConf::ERROR_SERVER);
        if ($result instanceof ResponseInterface) {
            return $result->withBody(new SwooleStream($output));
        }
        return $output;
    }
}
