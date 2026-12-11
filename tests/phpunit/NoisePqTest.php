<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Crypto\MlKem512;
use MVO\Protocol\SchemaCodec;
use MVO\Transport\{NoisePq,NoisePqPolicy,NoiseSession,WebSocket};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoisePqTest extends TestCase
{
    public function testSuccessKeyOnlyAcceptsCanonicalBase64AndExactly800Bytes():void
    {
        $raw=random_bytes(800);$value=base64_encode($raw);
        self::assertSame($raw,NoisePq::successKey($value));
        self::assertSame($raw,NoisePq::successKey(rtrim($value,'=')));
        foreach([null,''," $value",$value."\n",substr($value,0,8).'='.substr($value,8),$value.'=',base64_encode(random_bytes(799)),base64_encode(random_bytes(801)),str_repeat('A',1066).'B=']as$invalid)self::assertNull(NoisePq::successKey($invalid));
    }
    public static function malformedHello():iterable
    {
        $valid="\x01\x00\x08MLKEM512\x02\x03\x20".str_repeat('K',800).'certificate';
        yield 'short'=>[substr($valid,0,813)];
        foreach([0,1,2,3,10,11,12,13]as$offset){$bad=$valid;$bad[$offset]=$bad[$offset]^"\x01";yield 'offset-'.$offset=>[$bad];}
    }
    #[DataProvider('malformedHello')]
    public function testRejectsInvalidServerHelloBeforeEncapsulation(string $payload):void
    {
        $this->expectException(\UnexpectedValueException::class);NoisePq::serverHello($payload);
    }
    public function testWireTlvAndSchemaNumbers():void
    {
        $key=str_repeat('k',800);$ct=str_repeat('c',768);
        self::assertSame(['public'=>$key,'certificate'=>'chain'],NoisePq::serverHello("\x01\x00\x08MLKEM512\x02\x03\x20".$key.'chain'));
        self::assertSame("\x01\x03\x00".$ct,NoisePq::clientCiphertext($ct));
        self::assertSame(['tlv'=>"\x03\x03\x22\x11\x00".$key,'hash'=>"\x11\x00".$key],NoisePq::clientEphemeral($key));
        self::assertSame($ct,NoisePq::serverCiphertext("\x04\x03\x00".$ct.'extensions'));
        self::assertSame(9,SchemaCodec::fields('HandshakeMessage.ClientHello')['pqMode']['id']);
        self::assertSame(10,SchemaCodec::fields('HandshakeMessage.ClientHello')['extendedEphemeral']['id']);
        self::assertSame(6,SchemaCodec::fields('HandshakeMessage.ServerHello')['extendedCiphertext']['id']);
    }
    public static function invalidCiphertextTlv():iterable
    {
        yield [''];yield ["\x04\x03\x00".str_repeat('c',767)];yield ["\x01\x03\x00".str_repeat('c',768)];yield ["\x04\x03\x01".str_repeat('c',769)];
    }
    #[DataProvider('invalidCiphertextTlv')]
    public function testRejectsInvalidCiphertextTlv(string $tlv):void
    {
        $this->expectException(\UnexpectedValueException::class);NoisePq::serverCiphertext($tlv);
    }
    public function testEnableKeepsClassicAttemptsUntilSuccessfulHandshake():void
    {
        $kem=$this->createMock(MlKem512::class);$p=new NoisePqPolicy('enable',$kem);
        self::assertSame('enable',$p->forAttempt());self::assertTrue($p->handshakeFailed());
        self::assertNull($p->forAttempt());self::assertNull($p->forAttempt());
        $p->established();self::assertSame('enable',$p->forAttempt());
    }
    public function testEnforceNeverDowngrades():void
    {
        $p=new NoisePqPolicy('enforce',$this->createMock(MlKem512::class));
        self::assertFalse($p->handshakeFailed());self::assertSame('enforce',$p->forAttempt());
    }
    public function testMissingOptionalProviderUsesClassic():void
    {
        self::assertNull((new NoisePqPolicy('enable',null))->forAttempt());
        self::assertNull((new NoisePqPolicy(null,$this->createMock(MlKem512::class)))->forAttempt());
    }
    public function testEnforceFailsWithoutProvider():void
    {
        $this->expectException(\RuntimeException::class);(new NoisePqPolicy('enforce',null))->forAttempt();
    }
    public function testInvalidModeFailsBeforeAnyNetworkIo():void
    {
        $socket=$this->createMock(WebSocket::class);$socket->expects(self::never())->method('send');
        $this->expectException(\InvalidArgumentException::class);new NoiseSession($socket,pqMode:'automatic');
    }
}
