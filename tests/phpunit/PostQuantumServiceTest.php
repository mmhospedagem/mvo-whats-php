<?php
declare(strict_types=1);
namespace MVO\Tests;
use MVO\Auth\CredentialStore;
use MVO\Crypto\{OpenSslMlKem,XEdDsa};
use MVO\Protocol\BinaryNode;
use MVO\Service\{AbPropsService,PostQuantumService};
use MVO\Signal\{SignalProtocol,SignalStore};
use PHPUnit\Framework\TestCase;
final class PostQuantumServiceTest extends TestCase
{
    private SignalStore $store;private SignalProtocol $signal;private array $credentials;private array $nodes=[];private array $events=[];private array $config=[];private float $now=1000;
    protected function setUp():void
    {
        $kem=OpenSslMlKem::available();if($kem===null){if(getenv('MVO_MLKEM_LIBRARY'))self::fail('Configured provider unavailable');self::markTestSkipped('Optional ML-KEM provider unavailable');}
        $this->store=new SignalStore(':memory:');$this->credentials=CredentialStore::fresh();$this->credentials['registered']=true;$this->credentials['meJid']='5511000000000:1@s.whatsapp.net';$this->credentials['meLid']='10000:1@lid';$this->signal=new SignalProtocol($this->store,$this->credentials,$kem);$this->config=['pq_keys_upload'=>true,'pq_1on1_message_enabled'=>true,'pq_max_keys_on_server'=>5,'pq_batch_upload_size'=>2];
    }
    protected function tearDown():void{if(isset($this->store))$this->store->close();gc_collect_cycles();}
    private function service(?\Closure $query=null):PostQuantumService
    {
        return new PostQuantumService($this->store,$this->signal,fn(string $n):bool|int=>$this->config[$n]??false,fn():array=>$this->credentials,$query??function(BinaryNode $node):BinaryNode{$this->nodes[]=$node;$this->assertPrivateCounterparts($node);return new BinaryNode('iq',['type'=>'result']);},function(string $event,array $data):void{$this->events[]=[$event,$data];},fn():float=>$this->now);
    }
    private function assertPrivateCounterparts(BinaryNode $node):void
    {
        $keys=$node->child('pq_list')->content??[];$last=$node->child('pq_last_resort_key');if($last!==null)$keys[]=$last;
        foreach($keys as$key){$id=hexdec(bin2hex($key->child('id')->content));$saved=$this->store->getKyberPreKey($id);self::assertNotNull($saved);self::assertSame($saved['public'],$key->child('value')->content);self::assertSame($saved['signature'],$key->child('signature')->content);self::assertTrue(XEdDsa::verify($this->credentials['identityKeyPair']['public'],$saved['public'],$saved['signature']));}
    }
    public function testServerFlagsAreTypedAndClassicRemainsTheDefault():void
    {
        $spec=AbPropsService::catalogue();self::assertSame(21198,$spec['pq_keys_upload']['code']);self::assertFalse($spec['pq_keys_upload']['defaultValue']);self::assertFalse($spec['pq_1on1_message_enabled']['defaultValue']);
        $this->config['pq_keys_upload']=false;$p=$this->service();$p->tick();self::assertSame([],$this->nodes);self::assertFalse($p->oneToOneEnabled());self::assertFalse($p->eligible('10000:2@lid'));self::assertFalse($p->eligible('20000:99@lid'));self::assertFalse($p->eligible('5511000000001@s.whatsapp.net'));self::assertTrue($p->eligible('20000:2@lid'));
    }
    public function testSetFillAndLowPoolHaveStoredPrivateKeysAndBoundedBatches():void
    {
        $p=$this->service();$p->tick();self::assertCount(1,$this->nodes);self::assertNotNull($this->nodes[0]->child('pq_last_resort_key'));self::assertCount(2,$this->nodes[0]->child('pq_list')->content);self::assertTrue($this->store->pqMigrated());
        $p->tick(offlineComplete:false);self::assertCount(1,$this->nodes);
        $p->handleNode(new BinaryNode('notification',['type'=>'encrypt'],[new BinaryNode('pq_count',['value'=>'0'])]));$p->tick(offlineComplete:false);self::assertCount(2,$this->nodes);self::assertSame('add',$this->nodes[1]->child('op')->attrs['mode']);
        $p->tick();$p->tick();self::assertSame([2,2,2,1],array_map(static fn(BinaryNode $n):int=>count($n->child('pq_list')->content),$this->nodes));$p->tick();self::assertCount(4,$this->nodes);
        $p->invalidateAfterClassicUpload();self::assertFalse($this->store->pqMigrated());$p->tick();self::assertCount(5,$this->nodes);self::assertNotNull($this->nodes[4]->child('pq_last_resort_key'));
    }
    public function testUnknownUploadRetainsAndRetriesTheSameKeysAfterBackoff():void
    {
        $query=function(BinaryNode $node):BinaryNode{
            $this->nodes[]=$node;$this->assertPrivateCounterparts($node);
            if(count($this->nodes)===1)throw new \RuntimeException('test lost acknowledgement');
            if(count($this->nodes)===2)return new BinaryNode('iq',['type'=>'error'],[new BinaryNode('error',['code'=>'500'])]);
            return new BinaryNode('iq',['type'=>'result']);
        };
        $p=$this->service($query);
        $p->tick();self::assertFalse($this->store->pqMigrated());self::assertNotNull($this->store->getKyberPreKey(1));
        $p->tick();self::assertCount(1,$this->nodes);
        $this->now+=2;$p->tick();self::assertCount(2,$this->nodes);self::assertFalse($this->store->pqMigrated());
        $this->now+=4;$this->service($query)->tick();self::assertCount(3,$this->nodes);self::assertTrue($this->store->pqMigrated());
        self::assertEquals($this->nodes[0],$this->nodes[1]);self::assertEquals($this->nodes[0],$this->nodes[2]);
        self::assertStringNotContainsString('test lost acknowledgement',json_encode($this->events));
    }
    public function testRejectedUploadCleansNewKeysAndNeverMarksMigrated():void
    {
        $p=$this->service(function(BinaryNode $node):BinaryNode{$this->nodes[]=$node;$this->assertPrivateCounterparts($node);return new BinaryNode('iq',['type'=>'error'],[new BinaryNode('error',['code'=>'400'])]);});$p->tick();self::assertNull($this->store->getKyberPreKey(1));self::assertNull($this->store->latestKyberLastResortKey());self::assertFalse($this->store->pqMigrated());
    }
    public function testReentrantInvalidationCannotRestoreTheMigratedFlag():void
    {
        $p=null;$p=$this->service(function(BinaryNode $node)use(&$p):BinaryNode{$this->nodes[]=$node;$p->tick();$p->invalidateAfterClassicUpload();return new BinaryNode('iq',['type'=>'result']);});$p->tick();self::assertCount(1,$this->nodes);self::assertFalse($this->store->pqMigrated());
    }
}
