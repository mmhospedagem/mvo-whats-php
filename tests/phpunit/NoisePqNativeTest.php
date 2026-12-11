<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Crypto\{Crypto,OpenSslMlKem512};
use MVO\Protocol\BinaryNode;
use MVO\Tests\Fixtures\PqNoisePeer;
use MVO\Transport\NoiseSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../fixtures/PqNoisePeer.php';

final class NoisePqNativeTest extends TestCase
{
    private function kem():OpenSslMlKem512
    {
        $kem=OpenSslMlKem512::available();
        if($kem===null){if(getenv('MVO_MLKEM_LIBRARY'))self::fail('Configured ML-KEM-512 provider unavailable');self::markTestSkipped('Optional native ML-KEM-512 unavailable');}
        return $kem;
    }
    public static function handshakes():iterable
    {
        yield 'XX'=>[false,false,false];yield 'XX without static PQ key'=>[true,false,true];yield 'IK'=>[true,false,false];yield 'IK trailing extensions'=>[true,false,false,'extension'];yield 'XXfallback'=>[true,true,false];
    }
    #[DataProvider('handshakes')]
    public function testNativeHandshakeAndEncryptedTraffic(bool $resume,bool $fallback,bool $missingPq,string $suffix=''):void
    {
        $peer=new PqNoisePeer($this->kem(),$fallback);$peer->ciphertextSuffix=$suffix;
        $session=new NoiseSession($peer,rootPublicKey:$peer->root['public'],serverStaticKey:$resume?($fallback?Crypto::x25519KeyPair()['public']:$peer->server['public']):null,pqMode:'enforce',serverStaticPqKey:$resume&&!$missingPq?$peer->staticKem['public']:null,kem:$this->kem());
        $client=Crypto::x25519KeyPair();self::assertSame($peer->server['public'],$session->start($client['private'],$client['public'],'login payload'));
        self::assertSame($client['public'],$peer->clientStatic);self::assertSame('login payload',$peer->clientPayload);self::assertTrue($session->isAlive());
        self::assertSame($resume&&!$missingPq?6:2,$peer->hello['pqMode']);
        $success=$session->receiveNode(0);self::assertSame(base64_encode($peer->staticKem['public']),$success->attrs['static_pq_key']);
        self::assertNotSame($peer->ephemeralKem['public'],$peer->staticKem['public']);
        $node=new BinaryNode('iq',['id'=>'post-pq-handshake']);$session->sendNode($node);self::assertEquals([$node],$peer->received);$session->close();self::assertTrue($peer->closed);
    }
    public static function rejectedHandshakes():iterable
    {
        yield 'XX bad certificate'=>[false,false,'certificate'];yield 'fallback bad certificate'=>[true,true,'certificate'];yield 'IK corrupt ciphertext'=>[true,false,'ciphertext'];yield 'XX short TLV'=>[false,false,'tlv'];yield 'XX closed'=>[false,false,'closed'];yield 'IK closed'=>[true,false,'closed'];yield 'fallback closed'=>[true,true,'closed'];yield 'IK wrong static KEM'=>[true,false,'wrong-key'];
    }
    #[DataProvider('rejectedHandshakes')]
    public function testCannotEstablishUnauthenticatedOrClosedConnection(bool $resume,bool $fallback,string $fault):void
    {
        $peer=new PqNoisePeer($this->kem(),$fallback);
        $peer->corruptCertificate=$fault==='certificate';$peer->corruptCiphertext=$fault==='ciphertext';$peer->closeDuringHandshake=$fault==='closed';
        if($fault==='tlv')$peer->helloPayload='short';
        $pqKey=$fault==='wrong-key'?$peer->ephemeralKem['public']:$peer->staticKem['public'];
        $session=new NoiseSession($peer,rootPublicKey:$peer->root['public'],serverStaticKey:$resume?($fallback?Crypto::x25519KeyPair()['public']:$peer->server['public']):null,pqMode:'enforce',serverStaticPqKey:$resume?$pqKey:null,kem:$this->kem());$client=Crypto::x25519KeyPair();
        try{$session->start($client['private'],$client['public'],'payload');self::fail('Accepted invalid handshake');}
        catch(\RuntimeException){self::assertTrue($peer->closed);self::assertFalse($session->isAlive());}
        $this->expectException(\LogicException::class);$session->sendNode(new BinaryNode('iq'));
    }
}
