<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Aspect\ApiOutputAspect;
use Dleno\CommonCore\Conf\RequestConf;
use Dleno\CommonCore\Exception\Http\HttpException;
use Dleno\CommonCore\Middleware\Http\DefaultModuleBeforeMiddleware;
use Dleno\CommonCore\Tools\Crypt\OpenSslCrypt;
use Hyperf\Context\Context;
use Hyperf\Di\Aop\ProceedingJoinPoint;
use Hyperf\HttpMessage\Server\Response;
use Hyperf\HttpMessage\Stream\SwooleStream;
use Psr\Http\Message\ServerRequestInterface;

class ApiCryptHooksTest extends TestCase
{
    private const KEY = '0123456789abcdef';

    protected function tearDown(): void
    {
        foreach ([RequestConf::REQUEST_AES_KEY, RequestConf::REQUEST_ROUTE_VAL, RequestConf::IN_HTTP_SERVER] as $k) {
            Context::destroy($k);
        }
        parent::tearDown();
    }

    /** 直接调用 dataDecryption，返回写回 Context 的 parsedBody；抛出的异常原样上抛 */
    private function decrypt(DefaultModuleBeforeMiddleware $m, string $body, array $headers = []): array
    {
        $this->makeRequest('POST', $body, $headers);
        (fn () => $this->dataDecryption(0))->call($m);
        return (array) Context::get(ServerRequestInterface::class)->getParsedBody();
    }

    private function assertRejected(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail('expected HttpException');
        } catch (HttpException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame(400, $e->getCode());
        }
    }

    public function testDefaultDecryptionKeepsCoreBehaviour(): void
    {
        $this->setConfig('app.api_data_crypt', true);
        $m = new DefaultModuleBeforeMiddleware();
        Context::set(RequestConf::REQUEST_AES_KEY, self::KEY);
        //默认算法 CBC
        $cipher = OpenSslCrypt::encrypt('{"a":1}', self::KEY);
        $this->assertSame(['a' => 1], $this->decrypt($m, $cipher));
        //解密失败 / 明文 / 取不到 key 一律 Bad Request
        $this->assertRejected(fn () => $this->decrypt($m, 'not-a-cipher'), 'Bad Request');
        $this->assertRejected(fn () => $this->decrypt($m, '{"a":1}'), 'Bad Request');
        Context::set(RequestConf::REQUEST_AES_KEY, '');
        $this->assertRejected(fn () => $this->decrypt($m, $cipher), 'Bad Request');
        //关闭开关不处理
        $this->setConfig('app.api_data_crypt', false);
        $this->assertSame([], $this->decrypt($m, 'anything'));
    }

    /** 密文解出空对象、空数组是合法的无参数请求，放行；解出的不是 JSON（含 null）仍拒绝，明文 {} 仍拒绝。 */
    public function testEmptyJsonIsAValidRequestWithoutParameters(): void
    {
        $this->setConfig('app.api_data_crypt', true);
        $m = new DefaultModuleBeforeMiddleware();
        Context::set(RequestConf::REQUEST_AES_KEY, self::KEY);
        foreach (['{}', '[]', ' {} '] as $body) {
            $this->assertSame([], $this->decrypt($m, OpenSslCrypt::encrypt($body, self::KEY)), $body);
        }
        foreach (['null', 'garbage', '{"a":'] as $body) {
            $this->assertRejected(fn () => $this->decrypt($m, OpenSslCrypt::encrypt($body, self::KEY)), 'Bad Request');
        }
        $this->assertRejected(fn () => $this->decrypt($m, '{}'), 'Bad Request');
    }

    public function testHooksExpressProjectDifferences(): void
    {
        $this->setConfig('app.api_data_crypt', true);
        $this->setConfig('crypt.aes.cipher', OpenSslCrypt::AES_256_ECB);
        //New-Bank 式：debug 放行；取不到 key 只在需要校验时拒绝（Bad Request）；其余拒绝文案 Bad Request.
        $m = new class extends DefaultModuleBeforeMiddleware {
            public array $calls = [];
            protected function clientAesKey()
            {
                return Context::get(RequestConf::REQUEST_AES_KEY, '');
            }
            protected function onDecryptFailure(string $reason, bool $isCheck): void
            {
                $this->calls[] = [$reason, $isCheck];
                if ($reason === self::DECRYPT_KEY_MISSING && $isCheck) {
                    throw new HttpException('Bad Request', 400);
                }
                if ($reason === self::DECRYPT_INVALID_BODY) {
                    throw new HttpException('Bad Request.', 400);
                }
            }
        };
        Context::set(RequestConf::REQUEST_AES_KEY, self::KEY);
        $this->assertSame(['a' => 1], $this->decrypt($m, OpenSslCrypt::encrypt('{"a":1}', self::KEY, OpenSslCrypt::AES_256_ECB)));
        $this->assertRejected(fn () => $this->decrypt($m, 'not-a-cipher'), 'Bad Request.');
        $this->assertSame([[DefaultModuleBeforeMiddleware::DECRYPT_FAILED, true], [DefaultModuleBeforeMiddleware::DECRYPT_INVALID_BODY, true]], $m->calls);
        Context::set(RequestConf::REQUEST_AES_KEY, '');
        $this->assertRejected(fn () => $this->decrypt($m, 'xyz'), 'Bad Request');
        //非正式环境 debug：缺 key、解密失败都放行为空参数
        $m->calls = [];
        $this->assertSame([], $this->decrypt($m, 'xyz', ['Client-Debug' => '1']));
        $this->assertSame([[DefaultModuleBeforeMiddleware::DECRYPT_KEY_MISSING, false], [DefaultModuleBeforeMiddleware::DECRYPT_FAILED, false]], $m->calls);
    }

    private function joinPoint(mixed $result, string $class = 'App\Controller\Demo'): ProceedingJoinPoint
    {
        $p       = new ProceedingJoinPoint(fn () => $result, $class, 'index', []);
        $p->pipe = fn () => $result;
        return $p;
    }

    /** 把容器里的 LoggerFactory 换成记录 [channel, level, message] 的替身 */
    private function captureSystemLogs(): object
    {
        $sink = new class {
            public array $records = [];
        };
        $factory = new class($sink) extends \Hyperf\Logger\LoggerFactory {
            public function __construct(private object $sink)
            {
            }
            public function get($name = 'hyperf', $group = 'default'): \Psr\Log\LoggerInterface
            {
                $sink = $this->sink;
                return new class($sink, $name) extends \Psr\Log\AbstractLogger {
                    public function __construct(private object $sink, private string $name)
                    {
                    }
                    public function log($level, string|\Stringable $message, array $context = []): void
                    {
                        $this->sink->records[] = [$this->name, $level, (string) $message];
                    }
                };
            }
        };
        \Hyperf\Context\ApplicationContext::getContainer()->set(\Hyperf\Logger\LoggerFactory::class, $factory);
        return $sink;
    }

    public function testOutputAspectDefaultsAndHooks(): void
    {
        $this->setConfig('app.api_data_crypt', true);
        Context::set(RequestConf::IN_HTTP_SERVER, true);
        Context::set(RequestConf::REQUEST_ROUTE_VAL, 0);
        $this->makeRequest();
        $noLog = new class extends ApiOutputAspect {
            protected function shouldWriteLog(ProceedingJoinPoint $proceedingJoinPoint): bool
            {
                return false;
            }
        };
        //默认 CBC 加密响应体
        Context::set(RequestConf::REQUEST_AES_KEY, self::KEY);
        $out = $noLog->process($this->joinPoint((new Response())->withBody(new SwooleStream('{"ok":1}'))));
        $this->assertSame('{"ok":1}', OpenSslCrypt::decrypt((string) $out->getBody(), self::KEY));
        //字符串结果同样加密；空串 key 照常加密（与升级前一致）
        Context::set(RequestConf::REQUEST_AES_KEY, '');
        $this->assertSame('{"ok":1}', OpenSslCrypt::decrypt($noLog->process($this->joinPoint('{"ok":1}')), ''));
        //取不到 key（false）→ 默认 Encrypt Error，并记一条 ENCRYPT 警告
        Context::set(RequestConf::REQUEST_AES_KEY, false);
        $missing = $this->captureSystemLogs();
        $this->assertStringContainsString('Encrypt Error', (string) $noLog->process($this->joinPoint('{"ok":1}')));
        $this->assertSame([['ENCRYPT', 'warning', 'client aes key unavailable']], $missing->records);

        //项目覆写：ECB + 自定义失败输出 + 按类名跳过加密
        $this->setConfig('crypt.aes.cipher', OpenSslCrypt::AES_256_ECB);
        $custom = new class extends ApiOutputAspect {
            protected function shouldWriteLog(ProceedingJoinPoint $proceedingJoinPoint): bool
            {
                return false;
            }
            protected function outputAesKey()
            {
                throw new \RuntimeException('no app');
            }
            protected function onEncryptFailure($result, string $reason)
            {
                return 'ClientKey Is Error:' . $reason;
            }
        };
        $logs = $this->captureSystemLogs();
        $this->assertSame('ClientKey Is Error:key_error', $custom->process($this->joinPoint('{"ok":1}')));
        //覆写失败输出的项目不记 ENCRYPT 日志；默认实现取密钥抛异常时记一条
        $this->assertSame([], $logs->records);
        $throwing = new class extends ApiOutputAspect {
            protected function shouldWriteLog(ProceedingJoinPoint $proceedingJoinPoint): bool
            {
                return false;
            }
            protected function outputAesKey()
            {
                throw new \RuntimeException('no app');
            }
        };
        $this->assertStringContainsString('Encrypt Error', (string) $throwing->process($this->joinPoint('{"ok":1}')));
        $this->assertSame([['ENCRYPT', 'warning', 'no app']], $logs->records);
        Context::destroy(ApiOutputAspect::CTX_ENCRYPT_ERROR);
        //关闭开关、不在 HTTP 请求里：原样返回
        $this->setConfig('app.api_data_crypt', false);
        $this->assertSame('{"ok":1}', $noLog->process($this->joinPoint('{"ok":1}')));
        Context::destroy(RequestConf::IN_HTTP_SERVER);
        $this->setConfig('app.api_data_crypt', true);
        $this->assertSame('{"ok":1}', $noLog->process($this->joinPoint('{"ok":1}')));
    }
}
