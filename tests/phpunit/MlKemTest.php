<?php
declare(strict_types=1);
namespace MVO\Tests;
use MVO\Crypto\OpenSslMlKem;
use PHPUnit\Framework\TestCase;
final class MlKemTest extends TestCase
{
    private function provider():OpenSslMlKem
    {
        $provider=OpenSslMlKem::available();
        if($provider===null){if(getenv('MVO_MLKEM_LIBRARY'))self::fail('Configured ML-KEM provider unavailable');self::markTestSkipped('Optional OpenSSL 3.5 ML-KEM provider unavailable');}
        return $provider;
    }
    public function testNativeRoundTripAndImplicitRejection():void
    {
        $kem=$this->provider();$pair=$kem->keyPair();self::assertSame(1568,strlen($pair['public']));$enc=$kem->encapsulate($pair['public']);self::assertSame(1568,strlen($enc['ciphertext']));self::assertSame(32,strlen($enc['secret']));self::assertSame($enc['secret'],$kem->decapsulate($pair['private'],$enc['ciphertext']));
        $changed=$enc['ciphertext'];$changed[100]=chr(ord($changed[100])^1);self::assertNotSame($enc['secret'],$kem->decapsulate($pair['private'],$changed));
    }
    public function testWhatsAppWebDecapsulationVector():void
    {
        $v=json_decode(file_get_contents(__DIR__.'/fixtures/pqxdh-wa-vectors.json'),true,512,JSON_THROW_ON_ERROR)['kem'];
        self::assertSame($v['sharedSecretHex'],bin2hex($this->provider()->decapsulate(hex2bin($v['pkcs8Hex']),hex2bin($v['ciphertextHex']))));
    }
    public function testRejectsTruncatedCiphertext():void{$kem=$this->provider();$pair=$kem->keyPair();$this->expectException(\InvalidArgumentException::class);$kem->decapsulate($pair['private'],str_repeat('x',1567));}
    public function testRejectsMalformedPublicKey():void{$kem=$this->provider();$this->expectException(\RuntimeException::class);$kem->encapsulate(str_repeat("\xff",1568));}
}
