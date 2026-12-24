<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Logger\LoggerConfig;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * 日志换行：每条日志只占一行，JSON 内容里的换行解码后与原文一致。
 */
class LogLineBreakTest extends TestCase
{
    /** 按包内默认配置写一条日志，返回写入文件的完整内容。 */
    private function write(string $message, array $context = []): string
    {
        $dir = sys_get_temp_dir() . '/common-core-log-' . bin2hex(random_bytes(6));
        $config = LoggerConfig::fileHandler('line.log', Level::Info, 1);
        $config['constructor']['filename'] = $dir . '/line.log';
        $handler = new $config['class'](...$config['constructor']);
        $handler->setFormatter(new $config['formatter']['class'](...$config['formatter']['constructor']));
        (new Logger('Test', [$handler]))->info($message, $context);
        $handler->close();

        $content = '';
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
                continue;
            }
            $content .= file_get_contents($file->getPathname());
            unlink($file->getPathname());
        }
        rmdir($dir);
        return $content;
    }

    /** 核对只有一行，返回按 || 拆开的字段：3 为消息，4 为上下文。 */
    private function fields(string $line): array
    {
        self::assertSame(1, substr_count($line, "\n"));
        self::assertStringEndsWith("\n", $line);
        self::assertStringNotContainsString("\r", $line);
        return explode('||', $line);
    }

    #[DataProvider('contents')]
    public function testContextIsRestoredExactly(string $content): void
    {
        $fields = $this->fields($this->write('异步通知请求', ['content' => $content, 'list' => [[$content]]]));

        self::assertSame(['content' => $content, 'list' => [[$content]]], json_decode($fields[4], true));
    }

    public static function contents(): array
    {
        return [
            '换行'               => ["a\nb"],
            '回车换行'           => ["a\r\nb"],
            '单独回车'           => ["a\rb"],
            '首尾与连续换行'     => ["\n\na\n\n"],
            '只有换行'           => ["\n"],
            '反斜杠加 n'         => ['C:\new\report'],
            '两个反斜杠加 n'     => ['a\\\\nb'],
            '反斜杠后接换行'     => ["a\\\nb"],
            '带排版的 JSON'      => ["{\n  \"id\": \"1\",\r\n  \"note\": \"a\\nb\\\\n c\"\n}"],
            '压缩的 JSON'        => ['{"id":"1","note":"a\nb"}'],
            '数组形式的 JSON'    => ["[\n  1,\n  2\n]"],
            '表单正文'           => ['a=1&b=x%0Ay'],
            'XML'                => ["<xml>\n\t<id>1</id>\n</xml>"],
            'PEM'                => ["-----BEGIN KEY-----\nAbc+/=\n-----END KEY-----\n"],
            '中文与行分隔符'     => ["第一行\n第二行\u{2028}第三行"],
            '空字符串'           => [''],
        ];
    }

    #[DataProvider('messages')]
    public function testMessageStaysOnOneLine(string $message, string $expected): void
    {
        self::assertSame($expected, $this->fields($this->write($message))[3]);
    }

    public static function messages(): array
    {
        return [
            '普通文本的换行换成空格'       => ["第一行\n第二行\r\n第三行\r第四行", '第一行 第二行 第三行 第四行'],
            'SQL 多行'                     => ["[1.2] select *\nfrom t\nwhere a = 'x\\ny'", "[1.2] select * from t where a = 'x\\ny'"],
            '大括号开头的 JSON 消息'       => ['{"msg":"x\ny"}', '{"msg":"x\ny"}'],
            '中括号开头的 JSON 消息'       => ['["x\r\ny"]', '["x\r\ny"]'],
            '接口日志已换成 \n 的应答'     => ['Response::{\n  "code": 0\n}', 'Response::{\n  "code": 0\n}'],
            '没有换行的内容原样写入'       => ['path=C:\\\\tmp a  b', 'path=C:\\\\tmp a  b'],
        ];
    }

    public function testExceptionInContextStaysOnOneLine(): void
    {
        $error = new \RuntimeException("外层\n说明", 0, new \LogicException("内层\r\n原因"));
        $fields = $this->fields($this->write('error', ['exception' => $error]));
        $text = json_decode($fields[4], true)['exception'];

        self::assertStringContainsString("外层\n说明", $text);
        self::assertStringContainsString("\n[previous exception]", $text);
        self::assertStringContainsString("内层\r\n原因", $text);
    }
}
