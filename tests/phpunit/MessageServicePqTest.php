<?php
declare(strict_types=1);
namespace MVO\Tests;
use MVO\Auth\CredentialStore;
use MVO\Crypto\OpenSslMlKem;
use MVO\Message\{MessageCodec,MessageService};
use MVO\Protocol\{BinaryNode,Jid};
use MVO\Service\PostQuantumService;
use MVO\Signal\{SignalProtocol,SignalStore};
use PHPUnit\Framework\TestCase;

final class MessageServicePqTest extends TestCase
{
    private array $aliceCredentials;private array $bobCredentials;private SignalStore $aliceStore;private SignalStore $bobStore;private SignalProtocol $alice;private SignalProtocol $bob;private MessageService $service;private array $one;private array $kyber;private array $sent=[];private array $events=[];private array $keyFetches=[];
    protected function setUp():void
    {
        $kem=OpenSslMlKem::available();if($kem===null){if(getenv('MVO_MLKEM_LIBRARY'))self::fail('Configured ML-KEM unavailable');self::markTestSkipped('Optional ML-KEM provider unavailable');}
        $this->aliceCredentials=self::credentials('10000:5@lid');$this->bobCredentials=self::credentials('20000@lid');$this->aliceStore=new SignalStore(':memory:');$this->bobStore=new SignalStore(':memory:');$this->alice=new SignalProtocol($this->aliceStore,$this->aliceCredentials,$kem);$this->bob=new SignalProtocol($this->bobStore,$this->bobCredentials,$kem);$this->newBundle();$this->service=$this->makeService();
    }
    protected function tearDown():void{if(isset($this->aliceStore))$this->aliceStore->close();if(isset($this->bobStore))$this->bobStore->close();gc_collect_cycles();}
    private static function credentials(string $lid):array{$c=CredentialStore::fresh();$c['registered']=true;$c['serverHasPreKeys']=true;$c['meJid']=$lid;$c['meLid']=$lid;$c['signedIdentity']=['details'=>'synthetic-fixture','accountSignatureKey'=>random_bytes(32),'accountSignature'=>random_bytes(64),'deviceSignature'=>random_bytes(64)];return $c;}
    private function newBundle():void{$this->one=$this->bobStore->generatePreKeys(1)[0];$id=$this->bobStore->reserveKyberPreKeyIds(1);$this->kyber=$this->bob->generateKyberPreKey($id);}
    private function makeService():MessageService
    {
        return new MessageService($this->alice,$this->aliceStore,fn():array=>$this->aliceCredentials,static function(){},$this->query(...),function(BinaryNode $node):void{$this->sent[]=$node;},function(string $event,array $data):void{$this->events[]=[$event,$data];},abConfig:static fn(string $name):bool|int=>match($name){'pq_keys_upload','pq_1on1_message_enabled'=>true,'pq_batch_upload_size','pq_max_keys_on_server'=>1,default=>false});
    }
    private function query(BinaryNode $node):BinaryNode
    {
        if($node->tag==='message'){$this->sent[]=$node;return new BinaryNode('ack',['id'=>$node->attrs['id'],'class'=>'message']);}
        if(($node->attrs['xmlns']??'')==='usync')return new BinaryNode('iq',['type'=>'result'],[new BinaryNode('usync',[],[new BinaryNode('list',[],[new BinaryNode('user',['jid'=>'20000@lid'],[new BinaryNode('devices',[],[new BinaryNode('device-list',[],[new BinaryNode('device',['id'=>'0'])])])])])])]);
        if(($node->attrs['type']??'')==='get'&&($node->attrs['xmlns']??'')==='encrypt'&&$node->child('key')!==null){$this->keyFetches[]=$node;return new BinaryNode('iq',['type'=>'result'],[new BinaryNode('list',[],[new BinaryNode('user',['jid'=>'20000@lid'],$this->bundleChildren(true))])]);}
        return new BinaryNode('iq',['type'=>'result']);
    }
    private function bundleChildren(bool $pq):array
    {
        $signed=$this->bobCredentials['signedPreKey'];$children=[new BinaryNode('registration',[],pack('N',$this->bobCredentials['registrationId'])),new BinaryNode('identity',[],$this->bobCredentials['identityKeyPair']['public']),new BinaryNode('skey',[],[new BinaryNode('id',[],substr(pack('N',$signed['id']),1)),new BinaryNode('value',[],$signed['public']),new BinaryNode('signature',[],$signed['signature'])]),new BinaryNode('key',[],[new BinaryNode('id',[],substr(pack('N',$this->one['id']),1)),new BinaryNode('value',[],$this->one['public'])])];if($pq)$children[]=PostQuantumService::keyNode('pqkey',$this->kyber);return $children;
    }
    private function send():BinaryNode{$this->service->sendText('20000@lid','Mensagem PQ');return array_values(array_filter($this->sent,static fn(BinaryNode $n):bool=>$n->tag==='message'))[0];}
    private function requestRetry(BinaryNode $message,bool $pq):void
    {
        $children=$this->bundleChildren($pq);$registration=array_shift($children);$request=new BinaryNode('receipt',['id'=>$message->attrs['id'],'from'=>'20000@lid','type'=>'retry'],[new BinaryNode('retry',['id'=>$message->attrs['id'],'count'=>'2','v'=>'1']),$registration,new BinaryNode('keys',[],$children)]);$this->service->handleNode($request);$this->service->drainPending();
    }
    public function testRealHybridTextAndReplyCrossMessageServiceWithV4Metadata():void
    {
        $node=$this->send();self::assertSame('true',$this->keyFetches[0]->child('key')->attrs['pqsupport']);$enc=$node->child('participants')->child('to')->child('enc');self::assertSame('pq',$enc->attrs['session_type']);self::assertSame(0x44,ord($enc->content[0]));
        $events=[];$receive=new MessageService($this->bob,$this->bobStore,fn():array=>$this->bobCredentials,static function(){},static fn():never=>throw new \LogicException('Receiving must not query'),static function(){},static function(string $name,array $data)use(&$events):void{$events[]=[$name,$data];});
        $receive->handleNode(new BinaryNode('message',['from'=>'10000:5@lid','id'=>$node->attrs['id'],'t'=>'100'],[$enc]));$messages=array_values(array_filter($events,static fn(array $e):bool=>$e[0]==='message'));self::assertCount(1,$messages);self::assertSame('Mensagem PQ',$messages[0][1]['text']);
        $reply=$this->bob->encrypt('10000:5@lid',MessageCodec::pad(MessageCodec::encode(['conversation'=>'Resposta PQ'])),true);$this->service->handleNode(new BinaryNode('message',['from'=>'20000@lid','id'=>'PQ-REPLY','t'=>'101'],[new BinaryNode('enc',['type'=>$reply['type'],'session_type'=>'pq'],$reply['ciphertext'])]));$received=array_values(array_filter($this->events,static fn(array $e):bool=>$e[0]==='message'));self::assertSame('Resposta PQ',$received[0][1]['text']);
    }
    public function testRetryWithKyberRefreshesTheTwinAndWithoutKyberUsesClassic():void
    {
        $node=$this->send();$this->newBundle();$this->requestRetry($node,true);$messages=array_values(array_filter($this->sent,static fn(BinaryNode $n):bool=>$n->tag==='message'));self::assertCount(2,$messages);self::assertSame('pq',$messages[1]->child('enc')->attrs['session_type']);self::assertSame('Mensagem PQ',MessageCodec::decode(MessageCodec::unpad($this->bob->decrypt('10000:5@lid',$messages[1]->child('enc')->attrs['type'],$messages[1]->child('enc')->content,true)))['text']);
        // A different outgoing message has an independent retry state.
        $this->service->sendText('20000@lid','Classic retry');$messages=array_values(array_filter($this->sent,static fn(BinaryNode $n):bool=>$n->tag==='message'));$last=end($messages);$this->newBundle();$this->requestRetry($last,false);$messages=array_values(array_filter($this->sent,static fn(BinaryNode $n):bool=>$n->tag==='message'));$retry=end($messages);self::assertArrayNotHasKey('session_type',$retry->child('enc')->attrs);self::assertSame(0x33,ord($retry->child('enc')->content[0]));self::assertNull($this->aliceStore->getSession('20000@lid',true));
    }
    public function testForgedRetryKyberCannotMutateTrustedSessionOrSend():void
    {
        $node=$this->send();$before=$this->aliceStore->getSession('20000@lid',true);$this->newBundle();$this->kyber['signature'][0]=chr(ord($this->kyber['signature'][0])^1);$this->requestRetry($node,true);
        self::assertSame($before,$this->aliceStore->getSession('20000@lid',true));self::assertCount(1,array_filter($this->sent,static fn(BinaryNode $n):bool=>$n->tag==='message'));$errors=array_values(array_filter($this->events,static fn(array $e):bool=>$e[0]==='message_error'));self::assertSame('recipient_retry_failed',$errors[0][1]['reason']);
    }
    public function testKyberRetryKeysAreDurableAndNeverOfferedToOwnDevices():void
    {
        $wire=\MVO\Signal\SignalCodec::writeMessage($this->aliceCredentials['signedPreKey']['public'],0,0,str_repeat('x',16)).str_repeat('a',8);
        foreach(['20000@lid','10000@lid']as$from)for($i=0;$i<2;$i++)$this->service->handleNode(new BinaryNode('message',['from'=>$from,'id'=>'missing-'.$from,'t'=>'100'],[new BinaryNode('enc',['type'=>'msg'],$wire)]));
        $keys=[];foreach($this->sent as$n)if($n->tag==='receipt'&&$n->child('keys')!==null)$keys[$n->attrs['to']]=$n->child('keys');self::assertNotNull($keys['20000@lid']->child('pqkey'));self::assertNull($keys['10000@lid']->child('pqkey'));
    }
    public function testMissingOptionalProviderKeepsTheClassicWireEvenWithFlagsEnabled():void
    {
        $previous=getenv('MVO_MLKEM_LIBRARY');putenv('MVO_MLKEM_LIBRARY='.sys_get_temp_dir().'/mvo-nonexistent-mlkem-provider');
        try{$this->alice=new SignalProtocol($this->aliceStore,$this->aliceCredentials);}finally{putenv($previous===false?'MVO_MLKEM_LIBRARY':'MVO_MLKEM_LIBRARY='.$previous);}
        self::assertFalse($this->alice->supportsPostQuantum());$this->service=$this->makeService();$node=$this->send();$enc=$node->child('participants')->child('to')->child('enc');self::assertArrayNotHasKey('pqsupport',$this->keyFetches[0]->child('key')->attrs);self::assertArrayNotHasKey('session_type',$enc->attrs);self::assertSame(0x33,ord($enc->content[0]));self::assertSame('Mensagem PQ',MessageCodec::decode(MessageCodec::unpad($this->bob->decrypt('10000:5@lid',$enc->attrs['type'],$enc->content)))['text']);
    }
    public function testMixedEncryptionCarriersSelectThePqScopeForTheEntireStanza():void
    {
        $node=$this->send();$enc=$node->child('participants')->child('to')->child('enc');$this->bob->decrypt('10000:5@lid',$enc->attrs['type'],$enc->content,true);
        $reply=$this->bob->encrypt('10000:5@lid',MessageCodec::pad(MessageCodec::text('Mixed carriers')),true);
        $invalid=\MVO\Signal\SignalCodec::writeMessage($this->bobCredentials['signedPreKey']['public'],0,0,str_repeat('x',16)).str_repeat('a',8);
        $this->service->handleNode(new BinaryNode('message',['from'=>'20000@lid','id'=>'MIXED-PQ','t'=>'102'],[new BinaryNode('enc',['type'=>'msg'],$invalid),new BinaryNode('enc',['type'=>$reply['type'],'session_type'=>'pq'],$reply['ciphertext'])]));
        $events=array_values(array_filter($this->events,static fn(array $e):bool=>in_array($e[0],['message','message_error'],true)));self::assertCount(1,$events);self::assertSame('message',$events[0][0]);self::assertSame('Mixed carriers',$events[0][1]['text']);
    }
    public function testGroupSenderKeyDistributionUsesPqWhileGroupContentRemainsSkmsg():void
    {
        $this->send();$group='100-200@g.us';$sender=new \MVO\Message\GroupTransport($this->alice,$this->aliceStore,static fn():never=>throw new \LogicException('Prepared plan must not query'),static fn():array=>[],static function(){},fn():array=>$this->aliceCredentials,postQuantum:$this->service->postQuantum());
        $plan=['group'=>$group,'sender'=>'10000:5@lid','mode'=>'lid','devices'=>['20000@lid'],'fingerprint'=>hash('sha256','synthetic-members')];$wire=$sender->prepare($group,'GROUP-PQ',MessageCodec::text('Group PQ distribution'),plan:$plan);
        $carrier=$wire->child('participants')->child('to')->child('enc');self::assertSame('pq',$carrier->attrs['session_type']);self::assertSame('skmsg',$wire->child('enc')->attrs['type']);self::assertArrayNotHasKey('session_type',$wire->child('enc')->attrs);
        $receive=new \MVO\Message\GroupTransport($this->bob,$this->bobStore,static fn():never=>throw new \LogicException('Receive must not query'),static fn():array=>[],static function(){},fn():array=>$this->bobCredentials);
        $raw=$receive->processIncoming(new BinaryNode('message',['from'=>$group,'participant'=>'10000:5@lid'],[$carrier,$wire->child('enc')]));self::assertSame('Group PQ distribution',MessageCodec::decode($raw)['text']);self::assertNull($this->bobStore->getSession('10000:5@lid'));
    }
}
