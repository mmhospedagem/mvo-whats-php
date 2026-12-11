<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Auth\CredentialStore;
use MVO\Crypto\MlKem512;
use MVO\Protocol\BinaryNode;
use MVO\Transport\{NodeSession,NoiseSession,WebSocket};
use MVO\WaClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WaClientNoisePqTest extends TestCase
{
    private string $directory;
    private array $clients=[];
    private string|false $library;
    protected function setUp():void
    {
        $this->directory=sys_get_temp_dir().'/mvo-noise-pq-'.bin2hex(random_bytes(8));
        $this->library=getenv('MVO_MLKEM_LIBRARY');
    }
    protected function tearDown():void
    {
        foreach($this->clients as$client)$client->disconnect();$this->clients=[];gc_collect_cycles();
        foreach(glob($this->directory.'/*/*')?:[]as$f)unlink($f);
        foreach(glob($this->directory.'/*')?:[]as$d)rmdir($d);
        if(is_dir($this->directory))rmdir($this->directory);
        if($this->library===false)putenv('MVO_MLKEM_LIBRARY');else putenv('MVO_MLKEM_LIBRARY='.$this->library);
    }
    private function client(callable $factory,?string $mode=null,?MlKem512 $kem=null):WaClient
    {
        $client=new WaClient(authDirectory:$this->directory,sessionFactory:$factory,autoReconnect:false,automaticMaintenance:false,noisePq:$mode,noiseKem:$kem);
        $this->clients[]=$client;return $client;
    }
    private function paired(string $static,?string $pq):void
    {
        $c=CredentialStore::fresh();$c['registered']=true;$c['meJid']='5511999999999:12@s.whatsapp.net';$c['serverHasPreKeys']=true;$c['serverStaticKey']=$static;
        if($pq!==null)$c['serverStaticPqKey']=$pq;
        $store=new CredentialStore($this->directory);$store->save($c);$store->close();
    }
    private function saved():array
    {
        $store=new CredentialStore($this->directory);try{return $store->load();}finally{$store->close();}
    }
    public function testEnforceWithoutNativeProviderRejectsBeforeOpeningSocket():void
    {
        putenv('MVO_MLKEM_LIBRARY=/nonexistent/mvo-pq-no-provider');$calls=0;
        $client=$this->client(function()use(&$calls){$calls++;throw new \RuntimeException('Socket factory must not execute');},'enforce');
        try{$client->connect();self::fail('Connected without KEM');}catch(\RuntimeException $e){self::assertStringContainsString('Enforced PQ Noise requires',$e->getMessage());}
        self::assertSame(0,$calls);self::assertFalse($client->isConnected());
        $store=new CredentialStore($this->directory);$store->acquire();$store->close();
    }
    public function testDirectNoiseStartFailsWithoutSendingWhenProviderMissing():void
    {
        putenv('MVO_MLKEM_LIBRARY=/nonexistent/mvo-pq-no-provider');
        $socket=$this->createMock(WebSocket::class);$socket->expects(self::never())->method('send');$socket->expects(self::once())->method('close');
        $session=new NoiseSession($socket,pqMode:'enable');$pair=\MVO\Crypto\Crypto::x25519KeyPair();
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('PQ Noise requires');$session->start($pair['private'],$pair['public'],'payload');
    }
    public function testEnableWithoutProviderWarnsOnlyOnceAndRetainsClassicConnection():void
    {
        putenv('MVO_MLKEM_LIBRARY=/nonexistent/mvo-pq-no-provider');$calls=0;$warnings=[];
        $client=$this->client(function()use(&$calls){$calls++;return new NoiseCredentialSession();},'enable');
        $client->on('noise_warning',function($event)use(&$warnings){$warnings[]=$event['code'];});
        $client->connect();$client->disconnect();$client->connect();
        self::assertSame(2,$calls);self::assertSame(['pq_unavailable'],$warnings);
    }
    public function testWarningCallbackCanStopBeforeFactoryRuns():void
    {
        $calls=0;$client=$this->client(function()use(&$calls){$calls++;return new NoiseCredentialSession();},'enable',$this->createMock(MlKem512::class));
        $client->on('noise_warning',fn()=>$client->stop());$client->connect();
        self::assertSame(0,$calls);self::assertFalse($client->isConnected());
    }
    public function testEnforceCannotSilentlyUseCustomClassicTransport():void
    {
        $session=$this->createMock(NodeSession::class);$session->expects(self::never())->method('start');$session->expects(self::once())->method('close');
        $client=$this->client(fn()=>$session,'enforce',$this->createMock(MlKem512::class));
        $this->expectException(\LogicException::class);$this->expectExceptionMessage('requires a NoiseSession');$client->connect();
    }
    public static function credentials():iterable
    {
        yield 'same static retains PQ'=>[false,null,true];yield 'changed static discards PQ'=>[true,null,false];yield 'invalid success preserves PQ'=>[false,'invalid',true];yield 'new canonical success key'=>[false,base64_encode(str_repeat('N',800)),true];yield 'unpadded success'=>[true,rtrim(base64_encode(str_repeat('N',800)),'='),true];
    }
    #[DataProvider('credentials')]
    public function testPersistsOnlySuccessKeyAndDropsStaleKeyOnStaticReplacement(bool $rotate,?string $success,bool $hasKey):void
    {
        $old=str_repeat('P',800);$this->paired(str_repeat($rotate?'x':'s',32),$old);
        $session=new NoiseCredentialSession();$client=$this->client(fn()=>$session);$client->connect();
        self::assertSame($rotate?null:$old,$this->saved()['serverStaticPqKey']??null);
        $session->incoming[]=new BinaryNode('success',$success===null?[]:['static_pq_key'=>$success]);$client->poll(0);
        $saved=$this->saved();self::assertSame(str_repeat('s',32),$saved['serverStaticKey']);
        self::assertSame($hasKey?($success!==null&&$success!=='invalid'?str_repeat('N',800):$old):null,$saved['serverStaticPqKey']??null);
        self::assertTrue($client->isConnected());$client->disconnect();
        self::assertSame($saved['serverStaticPqKey']??null,$this->saved()['serverStaticPqKey']??null);
    }
}

final class NoiseCredentialSession implements NodeSession
{
    public array $incoming=[];
    public function start(string $staticPrivate,string $staticPublic,string $clientPayload):string { return str_repeat('s',32); }
    public function sendNode(BinaryNode $node):void
    {
        if($node->tag==='iq')$this->incoming[]=new BinaryNode('iq',['id'=>$node->attrs['id'],'type'=>'result']);
    }
    public function receiveNode(float $timeoutSeconds=1):?BinaryNode { return array_shift($this->incoming); }
    public function close():void {}
}
