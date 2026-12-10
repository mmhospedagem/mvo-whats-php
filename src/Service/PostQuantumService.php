<?php
declare(strict_types=1);
namespace MVO\Service;
use MVO\Protocol\{BinaryData,BinaryNode,Jid};
use MVO\Signal\{SignalProtocol,SignalStore};

/** Bounded, synchronous PQ provisioning outside receive callbacks. No private keys in diagnostics. */
final class PostQuantumService
{
    private bool $busy=false;
    private bool $replenish=false;
    private float $retryAt=0;
    private int $epoch=0;
    /** @param \Closure(string):(bool|int|float|string) $config
     * @param \Closure():array<string,mixed> $credentials
     * @param \Closure(BinaryNode,float):BinaryNode $query
     * @param \Closure(string,array<string,mixed>):void $emit
     * @param \Closure():float|null $clock */
    public function __construct(private readonly SignalStore $store,private readonly SignalProtocol $signal,private readonly \Closure $config,private readonly \Closure $credentials,private readonly \Closure $query,private readonly \Closure $emit,private readonly ?\Closure $clock=null){}
    private function now():float{return $this->clock===null?microtime(true):($this->clock)();}
    public function busy():bool{return $this->busy;}
    public function uploadEnabled():bool{return $this->signal->supportsPostQuantum()&&($this->config)('pq_keys_upload')===true;}
    public function oneToOneEnabled():bool{return $this->uploadEnabled()&&($this->config)('pq_1on1_message_enabled')===true;}
    public function eligible(string $jid):bool
    {
        $address=Jid::parse($jid)->canonical();if($address->server!=='lid'||$address->device===99)return false;
        $credentials=($this->credentials)();foreach(['meLid','meJid']as$field){$own=$credentials[$field]??null;if(is_string($own)&&Jid::parse($own)->canonical()->bare()===$address->bare())return false;}return true;
    }
    /** Policy selects the scope; the selected session owns its version independently of policy changes. */
    public function useSession(string $jid):bool{return $this->oneToOneEnabled()&&$this->eligible($jid)&&$this->signal->hasSession($jid,true);}
    public function invalidateAfterClassicUpload():void{++$this->epoch;$this->store->setPqMigrated(false);$this->store->delete('signal-pq','provisioning');$this->replenish=false;}
    public function handleNode(BinaryNode $node):void
    {
        if($node->tag==='notification'&&($node->attrs['type']??'')==='encrypt'&&$node->child('pq_count')!==null){$this->replenish=true;($this->emit)('debug_notification',['type'=>'encrypt','kind'=>'pq_count']);}
    }
    /** @return array{runtimeSupported:bool,keyUploadEnabled:bool,oneToOneEnabled:bool,migrated:bool} */
    public function status():array{return ['runtimeSupported'=>$this->signal->supportsPostQuantum(),'keyUploadEnabled'=>$this->uploadEnabled(),'oneToOneEnabled'=>$this->oneToOneEnabled(),'migrated'=>$this->store->pqMigrated()];}

    /** At most one batch per loop. Full classic uploads always take priority. */
    public function tick(bool $classicPending=false,bool $offlineComplete=true):void
    {
        if($classicPending||$this->busy||!$this->uploadEnabled()||$this->now()<$this->retryAt)return;
        $this->busy=true;
        try{
            $credentials=($this->credentials)();if(($credentials['registered']??false)!==true)return;
            $owner=hash('sha256',$credentials['identityKeyPair']['public'].pack('N',$credentials['registrationId']));
            $raw=$this->store->get('signal-pq','provisioning');$state=$raw===null?null:BinaryData::decode($raw);
            if(!is_array($state)||($state['owner']??null)!==$owner){$this->store->setPqMigrated(false);$state=null;}
            $batch=$this->number('pq_batch_upload_size',10,1000);$maximum=$this->number('pq_max_keys_on_server',200,10000);$epoch=$this->epoch;
            if(!$this->store->pqMigrated()){
                $start=$this->store->reserveKyberPreKeyIds($maximum+1);$count=min($batch,$maximum);$lastResort=$this->signal->generateKyberPreKey(($start+$maximum)%0xffffff,true);$keys=$this->generate($start,$count);
                if(!$this->upload([self::keyNode('pq_last_resort_key',$lastResort),self::listNode($keys)],[$lastResort,...$keys]))return;
                if($epoch!==$this->epoch)return;
                $state=['owner'=>$owner,'next'=>($start+$count)%0xffffff,'remaining'=>$maximum-$count];
                $this->store->transaction(function()use($state):void{$this->save($state);$this->store->setPqMigrated(true);});
            }elseif($this->replenish||($offlineComplete&&($state['remaining']??0)>0)){
                $refill=$this->replenish;$this->replenish=false;
                $count=$refill?$batch:min($batch,$state['remaining']);$start=$refill?$this->store->reserveKyberPreKeyIds($count):$state['next'];$keys=$this->generate($start,$count);
                $accepted=$this->upload([new BinaryNode('op',['mode'=>'add']),self::listNode($keys)],$keys);
                if($epoch!==$this->epoch||!$this->store->pqMigrated())return;
                if(!$refill){$state['next']=($start+$count)%0xffffff;$state['remaining']=$accepted?$state['remaining']-$count:0;$this->save($state);}
            }
        }catch(\Throwable $error){$this->retryAt=$this->now()+60;($this->emit)('service_error',['operation'=>'signal.pq.upload','code'=>'pq_upload_failed','errorType'=>$error::class]);}
        finally{$this->busy=false;}
    }
    /** @param array<string,mixed> $state */
    private function save(array $state):void{$this->store->set('signal-pq','provisioning',BinaryData::encode($state));}
    private function number(string $name,int $default,int $maximum):int{$value=($this->config)($name);return is_int($value)&&$value>0?min($maximum,$value):$default;}
    /** @return list<array{id:int,public:string,private:string,signature:string,lastResort:bool}> */
    private function generate(int $start,int $count):array{return $this->store->transaction(function()use($start,$count):array{$keys=[];for($i=0;$i<$count;$i++)$keys[]=$this->signal->generateKyberPreKey(($start+$i)%0xffffff);return $keys;});}
    /** @param list<BinaryNode> $children
     * @param list<array{id:int,public:string,private:string,signature:string,lastResort:bool}> $keys */
    private function upload(array $children,array $keys):bool
    {
        // On an uncertain outcome, retain every private key and never replay this batch.
        try{$reply=($this->query)(new BinaryNode('iq',['type'=>'set','xmlns'=>'encrypt','to'=>'s.whatsapp.net'],$children),30);}
        catch(\Throwable $error){$this->retryAt=$this->now()+60;($this->emit)('service_error',['operation'=>'signal.pq.upload','code'=>'pq_upload_outcome_unknown','errorType'=>$error::class]);return false;}
        if($reply->tag==='iq'&&($reply->attrs['type']??'')==='error'){
            $this->retryAt=$this->now()+60;
            // A negative acknowledgement cannot remove keys from an earlier accepted upload.
            foreach($keys as$key)$this->store->removeKyberPreKey($key['id']);return false;
        }
        ServiceTransport::assertResult($reply,'signal.pq.upload');return true;
    }
    /** @param array{id:int,public:string,signature:string} $key */
    public static function keyNode(string $tag,array $key):BinaryNode{return new BinaryNode($tag,[],[new BinaryNode('id',[],substr(pack('N',$key['id']),1)),new BinaryNode('value',[],$key['public']),new BinaryNode('signature',[],$key['signature'])]);}
    /** @param list<array{id:int,public:string,signature:string}> $keys */
    private static function listNode(array $keys):BinaryNode{return new BinaryNode('pq_list',[],array_map(static fn(array $key):BinaryNode=>self::keyNode('key',$key),$keys));}
}
