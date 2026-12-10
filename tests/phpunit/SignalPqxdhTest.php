<?php
declare(strict_types=1);
namespace MVO\Tests;
use MVO\Auth\CredentialStore;
use MVO\Crypto\OpenSslMlKem;
use MVO\Signal\{SignalCodec,SignalProtocol,SignalStore};
use PHPUnit\Framework\TestCase;

/** Public synthetic WA Web fixtures from zapo e81eeded, never production credentials. */
final class SignalPqxdhTest extends TestCase
{
    private array $v;
    private array $paths=[];
    /** @var list<SignalStore> */private array $stores=[];
    protected function setUp():void{$this->v=json_decode(file_get_contents(__DIR__.'/fixtures/pqxdh-wa-vectors.json'),true,512,JSON_THROW_ON_ERROR);}
    protected function tearDown():void{foreach($this->stores as$s)$s->close();$this->stores=[];gc_collect_cycles();foreach($this->paths as$p)foreach(['','-wal','-shm']as$suffix)if(is_file($p.$suffix))unlink($p.$suffix);}
    private function kem():OpenSslMlKem{$p=OpenSslMlKem::available();if($p===null){if(getenv('MVO_MLKEM_LIBRARY'))self::fail('Configured provider unavailable');self::markTestSkipped('Optional OpenSSL ML-KEM unavailable');}return $p;}
    private function store(string $path=':memory:'):SignalStore{$s=new SignalStore($path);$this->stores[]=$s;return $s;}
    private function bob(bool $lastResort=false,string $path=':memory:'):array
    {
        $b=$this->v['pkmsg']['bob'];$credentials=CredentialStore::fresh();$credentials['registrationId']=$b['registrationId'];$credentials['identityKeyPair']=['private'=>hex2bin($b['identityPrivateKeyHex']),'public'=>substr(hex2bin($b['identityPublicKey33Hex']),1)];
        $signed=$b['signedPreKey'];$credentials['signedPreKey']=['id'=>$signed['id'],'private'=>hex2bin($signed['privateKeyHex']),'public'=>substr(hex2bin($signed['publicKey33Hex']),1),'signature'=>hex2bin($signed['signatureHex'])];
        $s=$this->store($path);$one=$b['oneTimePreKey'];$s->putPreKey($one['id'],['private'=>hex2bin($one['privateKeyHex']),'public'=>hex2bin($one['publicKey33Hex'])]);$k=$b['kyberPreKey'];$s->putKyberPreKey(['id'=>$k['id'],'public'=>hex2bin($k['publicKeyHex']),'private'=>hex2bin($k['pkcs8Hex']),'signature'=>hex2bin($k['signatureHex']),'lastResort'=>$lastResort]);return [$s,new SignalProtocol($s,$credentials,$this->kem()),$credentials];
    }
    public function testDecryptsWhatsAppWebPrekeyVectorsAndKeepsScopesSeparate():void
    {
        [$s,$bob]=$this->bob();foreach($this->v['pkmsg']['messages']as$m)self::assertSame($m['plaintextHex'],bin2hex($bob->decrypt('10001@lid','pkmsg',hex2bin($m['pkmsgHex']),true)));
        self::assertNull($s->getSession('10001@lid'));self::assertSame(4,$s->getSession('10001@lid',true)['version']);self::assertNull($s->getKyberPreKey($this->v['pkmsg']['bob']['kyberPreKey']['id']));self::assertNull($s->getPreKey($this->v['pkmsg']['bob']['oneTimePreKey']['id']));
    }
    public function testLastResortKeySurvivesAuthenticatedUse():void
    {
        [$s,$bob]=$this->bob(true);$m=$this->v['pkmsg']['messages'][0];self::assertSame($m['plaintextHex'],bin2hex($bob->decrypt('10001@lid','pkmsg',hex2bin($m['pkmsgHex']),true)));self::assertNotNull($s->latestKyberLastResortKey());
    }
    public function testChangedCiphertextCannotSpendKeysOrMutateSessions():void
    {
        [$s,$bob]=$this->bob();$m=hex2bin($this->v['pkmsg']['messages'][0]['pkmsgHex']);$m[strlen($m)-1000]=chr(ord($m[strlen($m)-1000])^1);
        try{$bob->decrypt('10001@lid','pkmsg',$m,true);self::fail('Corrupt hybrid message accepted');}catch(\UnexpectedValueException){}
        self::assertNull($s->getSession('10001@lid',true));self::assertNull($s->getIdentity('10001@lid'));self::assertNotNull($s->getKyberPreKey($this->v['pkmsg']['bob']['kyberPreKey']['id']));self::assertNotNull($s->getPreKey($this->v['pkmsg']['bob']['oneTimePreKey']['id']));
    }
    public function testBidirectionalHybridRatchetsCoexistWithClassicAndRejectKyberForgery():void
    {
        [$bs,$bob,$bc]=$this->bob();$as=$this->store();$ac=CredentialStore::fresh();$alice=new SignalProtocol($as,$ac,$this->kem());$b=$this->v['pkmsg']['bob'];$bundle=['registrationId'=>$b['registrationId'],'identityKey'=>$bc['identityKeyPair']['public'],'signedPreKey'=>array_intersect_key($bc['signedPreKey'],array_flip(['id','public','signature'])),'preKey'=>['id'=>$b['oneTimePreKey']['id'],'public'=>hex2bin($b['oneTimePreKey']['publicKey33Hex'])],'kyberKey'=>['id'=>$b['kyberPreKey']['id'],'public'=>hex2bin($b['kyberPreKey']['publicKeyHex']),'signature'=>hex2bin($b['kyberPreKey']['signatureHex'])]];
        $alice->ensureSession('20002@lid',$bundle);$classic=$as->getSession('20002@lid');$alice->ensureSession('20002@lid',$bundle,false,true);
        for($i=0;$i<4;$i++){
            $e=$alice->encrypt('20002@lid','hybrid '.$i,true);self::assertSame(0x44,ord($e['ciphertext'][0]));self::assertSame('hybrid '.$i,$bob->decrypt('10001@lid',$e['type'],$e['ciphertext'],true));$r=$bob->encrypt('10001@lid','reply '.$i,true);self::assertSame('reply '.$i,$alice->decrypt('20002@lid',$r['type'],$r['ciphertext'],true));
        }
        self::assertSame($classic,$as->getSession('20002@lid'));$before=$as->getSession('20002@lid',true);$bundle['kyberKey']['signature'][0]=chr(ord($bundle['kyberKey']['signature'][0])^1);
        try{$alice->ensureSession('20002@lid',$bundle,true,true);self::fail('Forged Kyber key accepted');}catch(\UnexpectedValueException){}
        self::assertSame($before,$as->getSession('20002@lid',true));self::assertSame($classic,$as->getSession('20002@lid'));
    }
    public function testV4WireVectorRetainsBothKyberFields():void
    {
        foreach($this->v['pkmsg']['messages']as$m){$wire=hex2bin($m['pkmsgHex']);$p=SignalCodec::readPreKeyMessage($wire);self::assertSame(4,$p['version']);self::assertSame($this->v['pkmsg']['bob']['kyberPreKey']['id'],$p['kyberPreKeyId']);self::assertSame($this->v['pkmsg']['kemCiphertextHex'],bin2hex($p['kyberCiphertext']));self::assertSame($m['counter'],$p['counter']);}
    }
    public function testHybridRatchetSurvivesReopenAfterOneTimeKeysWereConsumed():void
    {
        $path=tempnam(sys_get_temp_dir(),'mvo-pq-reopen-');$this->paths[]=$path;[$store,$bob,$credentials]=$this->bob(path:$path);[$first,$second]=$this->v['pkmsg']['messages'];self::assertSame($first['plaintextHex'],bin2hex($bob->decrypt('10001@lid','pkmsg',hex2bin($first['pkmsgHex']),true)));$store->close();unset($bob);
        $store=$this->store($path);$bob=new SignalProtocol($store,$credentials,$this->kem());self::assertSame($second['plaintextHex'],bin2hex($bob->decrypt('10001@lid','pkmsg',hex2bin($second['pkmsgHex']),true)));self::assertSame(0x44,ord($bob->encrypt('10001@lid','after restart',true)['ciphertext'][0]));self::assertNull($store->getSession('10001@lid'));
    }
}
