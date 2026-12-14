<?php

declare(strict_types=1);

namespace Dleno\CommonCore\Tests;

use Dleno\CommonCore\Tools\Crypt\OpenSslRsa;
use Dleno\CommonCore\Tools\Crypt\OpenSslRsa2;

class OpenSslRsaTest extends TestCase
{
    public function testRoundTripsInBothDirectionsAcrossChunks(): void
    {
        $res = openssl_pkey_new(['private_key_bits' => 1024, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($res, $private);
        $public = openssl_pkey_get_details($res)['key'];
        $plain  = str_repeat('多块明文-0123456789abcdef', 20); //远超单块上限，走多块

        foreach ([OpenSslRsa::class, OpenSslRsa2::class] as $class) {
            $this->assertSame($plain, $class::decryptByPublicKey($class::encryptedByPrivateKey($plain, $private), $public), $class);
            $this->assertSame($plain, $class::decryptByPrivateKey($class::encryptedByPublicKey($plain, $public), $private), $class);
            //无头尾的 base64 密钥内容同样可用（pem() 规整）
            $bare = preg_replace('/-----[^-]+-----|\s/', '', $public);
            $this->assertSame($plain, $class::decryptByPrivateKey($class::encryptedByPublicKey($plain, $bare), $private), $class);
            $this->assertFalse(@$class::encryptedByPrivateKey($plain, 'not a key'), $class);
        }
    }
}
