<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Crypto\{OpenSslMlKem,OpenSslMlKem512};
use PHPUnit\Framework\TestCase;

final class MlKem512Test extends TestCase
{
    private function kem():OpenSslMlKem512
    {
        $kem=OpenSslMlKem512::available();
        if($kem===null){if(getenv('MVO_MLKEM_LIBRARY'))self::fail('Configured ML-KEM-512 provider unavailable');self::markTestSkipped('Optional native ML-KEM-512 unavailable');}
        return $kem;
    }
    public function testRoundTripAndImplicitRejection():void
    {
        $kem=$this->kem();$pair=$kem->keyPair();self::assertSame(800,strlen($pair['public']));
        $enc=$kem->encapsulate($pair['public']);self::assertSame(768,strlen($enc['ciphertext']));self::assertSame(32,strlen($enc['secret']));
        self::assertSame($enc['secret'],$kem->decapsulate($pair['private'],$enc['ciphertext']));
        $changed=$enc['ciphertext'];$changed[0]=$changed[0]^"\x01";self::assertNotSame($enc['secret'],$kem->decapsulate($pair['private'],$changed));
    }
    public function testPrivateKeysCannotCrossParameterSets():void
    {
        $small=$this->kem();$large=OpenSslMlKem::available();self::assertNotNull($large);
        $pair=$large->keyPair();$enc=$small->encapsulate($small->keyPair()['public']);
        $this->expectException(\UnexpectedValueException::class);$this->expectExceptionMessage('algorithm mismatch');$small->decapsulate($pair['private'],$enc['ciphertext']);
    }
    public function testTruncatedCiphertextIsRejected():void
    {
        $kem=$this->kem();$pair=$kem->keyPair();$this->expectException(\InvalidArgumentException::class);$kem->decapsulate($pair['private'],str_repeat('c',767));
    }
    public function testMalformedPublicKeyIsRejected():void
    {
        $kem=$this->kem();$this->expectException(\RuntimeException::class);$kem->encapsulate(str_repeat("\xff",800));
    }
}
