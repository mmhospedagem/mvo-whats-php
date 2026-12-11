<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Auth\CredentialStore;
use MVO\Crypto\OpenSslMlKem512;
use MVO\Protocol\{BinaryNode,SchemaCodec};
use MVO\Tests\Fixtures\{NoisePeer,PqNoisePeer};
use MVO\Transport\{NoiseSession,WebSocket};
use MVO\WaClient;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../fixtures/PqNoisePeer.php';

final class WaClientNoisePqNativeTest extends TestCase
{
    private string $directory;
    private array $clients=[];
    protected function setUp():void { $this->directory=sys_get_temp_dir().'/mvo-client-pq-native-'.bin2hex(random_bytes(8)); }
    protected function tearDown():void
    {
        foreach($this->clients as$c)$c->disconnect();$this->clients=[];gc_collect_cycles();
        foreach(glob($this->directory.'/*/*')?:[]as$f)unlink($f);
        foreach(glob($this->directory.'/*')?:[]as$d)rmdir($d);
        if(is_dir($this->directory))rmdir($this->directory);
    }
    private function kem():OpenSslMlKem512
    {
        $p=OpenSslMlKem512::available();
        if($p===null){if(getenv('MVO_MLKEM_LIBRARY'))self::fail('Configured ML-KEM-512 unavailable');self::markTestSkipped('Optional ML-KEM-512 unavailable');}
        return $p;
    }
    private function saved():array
    {
        $store=new CredentialStore($this->directory);try{return $store->load();}finally{$store->close();}
    }
    public function testFullHandshakeStoresSuccessStaticPqKeyAndReopenedClientUsesIk():void
    {
        $kem=$this->kem();$firstPeer=new PqNoisePeer($kem);$peers=[];
        $creds=CredentialStore::fresh();$creds['registered']=true;$creds['serverHasPreKeys']=true;$creds['meJid']='5511999999999:12@s.whatsapp.net';
        $store=new CredentialStore($this->directory);$store->save($creds);$store->close();
        for($i=0;$i<2;$i++){
            $peer=$i===0?$firstPeer:new PqNoisePeer($kem);$peer->server=$firstPeer->server;$peer->staticKem=$firstPeer->staticKem;$peers[]=$peer;
            $client=new WaClient(authDirectory:$this->directory,automaticMaintenance:false,autoReconnect:false,noisePq:'enforce',sessionFactory:function()use($peer){$c=$this->saved();return new NoiseSession($peer,rootPublicKey:$peer->root['public'],serverStaticKey:$c['serverStaticKey']??null);});
            $this->clients[]=$client;$client->connect();$client->poll(0);
            self::assertTrue($client->isConnected());self::assertSame($i===0?2:6,$peer->hello['pqMode']);
            self::assertSame($firstPeer->staticKem['public'],$this->saved()['serverStaticPqKey']);
            self::assertNotSame($peer->ephemeralKem['public'],$this->saved()['serverStaticPqKey']);$client->disconnect();
        }
        self::assertSame(2,$this->saved()['loginCounter']);
    }
    public function testEnableFallsBackUntilClassicSucceedsThenTriesPqAgain():void
    {
        $kem=$this->kem();$first=new PqNoisePeer($kem);$first->corruptCertificate=true;$classic=new NoisePeer();$last=new PqNoisePeer($kem);$attempt=0;$time=0.0;$warnings=[];$captured=[];$fallbackDiagnostic=null;
        $factory=function()use(&$attempt,$first,$classic,$last,&$captured){
            $attempt++;
            if($attempt===1)return new NoiseSession($first,rootPublicKey:$first->root['public']);
            if($attempt===2){
                $socket=$this->createMock(WebSocket::class);
                $socket->method('send')->willReturnCallback(function($wire)use(&$captured){$captured=SchemaCodec::decode('HandshakeMessage',substr($wire,7))['clientHello'];});
                $socket->method('receive')->willThrowException(new \RuntimeException('WebSocket connection ended'));
                return new NoiseSession($socket);
            }
            $peer=$attempt===3?$classic:$last;return new NoiseSession($peer,rootPublicKey:$peer->root['public']);
        };
        $client=new WaClient(authDirectory:$this->directory,sessionFactory:$factory,noisePq:'enable',automaticMaintenance:false,reconnectMinSeconds:0.1,reconnectMaxSeconds:0.1,clock:function()use(&$time):float{return $time;},random:fn()=>0.5);
        $this->clients[]=$client;$client->on('noise_warning',function($e)use(&$warnings,&$fallbackDiagnostic){$warnings[]=$e['code'];if($e['code']==='pq_fallback')$fallbackDiagnostic=$e;});
        $client->connect();self::assertSame(1,$attempt);self::assertStringContainsString('signature is invalid',$fallbackDiagnostic['reason']);self::assertSame(\UnexpectedValueException::class,$fallbackDiagnostic['type']);$time=2;$client->poll(0);self::assertSame(2,$attempt);self::assertArrayNotHasKey('pqMode',$captured);
        $time=4;$client->poll(0);self::assertSame(3,$attempt);self::assertNotSame('',$classic->clientPayload);
        $client->disconnect();$client->connect();self::assertSame(4,$attempt);self::assertSame(2,$last->hello['pqMode']);
        self::assertSame(['pq_companion','pq_fallback'],$warnings);
    }
    public function testEnforceDoesNotFallbackAfterAuthenticationFailure():void
    {
        $kem=$this->kem();$bad=new PqNoisePeer($kem);$bad->corruptCertificate=true;$good=new PqNoisePeer($kem);$attempt=0;$warnings=[];
        $client=new WaClient(authDirectory:$this->directory,noisePq:'enforce',automaticMaintenance:false,sessionFactory:function()use(&$attempt,$bad,$good){$peer=++$attempt===1?$bad:$good;return new NoiseSession($peer,rootPublicKey:$peer->root['public']);});
        $this->clients[]=$client;$client->on('noise_warning',function($e)use(&$warnings){$warnings[]=$e['code'];});
        try{$client->connect();self::fail('Accepted invalid certificate');}catch(\UnexpectedValueException){}
        self::assertSame(1,$attempt);self::assertFalse($client->isConnected());$client->connect();
        self::assertSame(2,$good->hello['pqMode']);self::assertSame(['pq_companion'],$warnings);
    }
    public function testStopWhileRoutingFirstEncryptedFrameCannotMarkConnected():void
    {
        $peer=new PqNoisePeer($this->kem());$client=new WaClient(authDirectory:$this->directory,noisePq:'enforce',automaticMaintenance:false,autoReconnect:false,sessionFactory:fn()=>new NoiseSession($peer,rootPublicKey:$peer->root['public']));
        $this->clients[]=$client;
        $client->on('node',function($event)use($client){if($event['node']->tag==='success')$client->stop();});
        $client->connect();$client->poll(0);self::assertFalse($client->isConnected());self::assertFalse($client->isRunning());self::assertTrue($peer->closed);
    }
}
