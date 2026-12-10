<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Store\{KeyValueStore,SqliteStore,PdoStore,RedisStore,MongoStore};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoreLifecycleContractTest extends TestCase
{
    private const BACKENDS=['sqlite'=>SqliteStore::class,'pdo'=>PdoStore::class,'redis'=>RedisStore::class,'mongo'=>MongoStore::class];
    private string $path;
    private array $stores=[];
    private array $redis=[];
    private array $mongo=[];
    protected function setUp():void {$this->path=tempnam(sys_get_temp_dir(),'mvo-lifecycle-store-');}
    protected function tearDown():void
    {
        foreach($this->stores as$store)$store->close();$this->stores=[];gc_collect_cycles();
        foreach([$this->path,$this->path.'-wal',$this->path.'-shm']as$file)if(is_file($file))unlink($file);
    }
    public static function backends():iterable {foreach(array_keys(self::BACKENDS)as$name)yield $name=>[$name];}
    private function open(string $backend,string $session='shop'):KeyValueStore
    {
        $store=match($backend){
            'sqlite'=>new SqliteStore($this->path,$session),
            'pdo'=>new PdoStore(new \PDO('sqlite:'.$this->path),$session),
            'redis'=>new RedisStore(sessionId:$session,command:function(array $a):mixed{
                if($a[0]==='GET')return $this->redis[$a[1]]??null;
                if($a[0]!=='EVAL'||$a[2]!=='1')throw new \LogicException('Unexpected Redis command');
                $current=$this->redis[$a[3]]??'';$version=$current===''?'':explode("\n",$current,2)[0];if($version!==$a[4])return 0;
                $this->redis[$a[3]]=$a[5]."\n".$a[6];return 1;
            }),
            'mongo'=>new MongoStore(sessionId:$session,command:function(array $a):array{
                if(isset($a['find'])){$row=$this->mongo[$a['filter']['_id']]??null;return ['ok'=>1,'cursor'=>['firstBatch'=>$row===null?[]:[$row]]];}
                if(!isset($a['findAndModify']))throw new \LogicException('Unexpected Mongo command');
                $id=$a['query']['_id'];if(($this->mongo[$id]['version']??'')!==$a['query']['version'])return ['ok'=>1,'value'=>null];
                $this->mongo[$id]=['_id'=>$id]+$a['update']['$set'];return ['ok'=>1,'value'=>$this->mongo[$id]];
            }),
        };
        $this->stores[]=$store;return $store;
    }
    public function testEveryConcreteBackendHasLifecycleCoverage():void
    {
        $actual=[];
        foreach(glob(__DIR__.'/../../src/Store/*.php')as$file){$class='MVO\\Store\\'.basename($file,'.php');if(!class_exists($class))continue;$r=new \ReflectionClass($class);if(!$r->isAbstract()&&$r->implementsInterface(KeyValueStore::class))$actual[]=$class;}
        $expected=array_values(self::BACKENDS);sort($actual);sort($expected);self::assertSame($expected,$actual,'Add lifecycle coverage whenever a backend is introduced');
    }
    #[DataProvider('backends')]
    public function testClosingAStorePreservesBinaryRecordsInEverySeededDomain(string $backend):void
    {
        $records=['auth'=>['credentials'=>"auth\0\xff"],'signal.sessions'=>['peer'=>"ratchet\0\xfe"],'signal.identities'=>['peer'=>"identity\0"],'application.message-outbox'=>['MESSAGE'=>"ciphertext\0\xff"],'application.history'=>['MESSAGE'=>"history\0"],'application.appstate'=>['collection'=>"version\0"]];
        $store=$this->open($backend);$store->transaction(static function(KeyValueStore$s)use($records):void{foreach($records as$ns=>$rows)foreach($rows as$key=>$value)$s->set($ns,$key,$value);});
        $store->close();$store->close();$reopened=$this->open($backend);
        foreach($records as$ns=>$rows)self::assertSame($rows,$reopened->entries($ns),$ns.' was changed by close');
    }
    #[DataProvider('backends')]
    public function testKyberPrekeysAndMigrationSurviveCloseWithoutCrossingSessionBoundaries(string $backend):void
    {
        $store=new \MVO\Signal\SignalStore(':memory:','shop',$this->open($backend));
        $key=['id'=>0,'public'=>str_repeat('p',1568),'private'=>'opaque-test-pkcs8','signature'=>str_repeat('s',64),'lastResort'=>true];
        $store->putKyberPreKey($key);$store->setPqMigrated(true);$store->close();
        $restored=new \MVO\Signal\SignalStore(':memory:','shop',$this->open($backend));self::assertTrue($restored->pqMigrated());self::assertSame($key,$restored->latestKyberLastResortKey());$restored->consumeKyberPreKey(0);self::assertSame($key,$restored->getKyberPreKey(0));
        $one=[...$key,'id'=>1,'lastResort'=>false];$restored->putKyberPreKey($one);$restored->consumeKyberPreKey(1);self::assertNull($restored->getKyberPreKey(1));$restored->close();
        $other=new \MVO\Signal\SignalStore(':memory:','shop:other',$this->open($backend,'shop:other'));self::assertFalse($other->pqMigrated());self::assertNull($other->getKyberPreKey(0));$other->close();
    }
    #[DataProvider('backends')]
    public function testDeleteAndCloseMatchLiteralSessionAndNamespaceWithoutTouchingNeighbours(string $backend):void
    {
        $sessions=['shop','shop:2','shop*','shop?','shop[1]','shop\\2','loja-ação'];
        foreach($sessions as$id){$s=$this->open($backend,$id);$s->set('n','MESSAGE',$id);$s->set('n:other','MESSAGE','keep-'.$id);$s->close();}
        foreach($sessions as$id){$s=$this->open($backend,$id);$s->delete('n','MESSAGE');$s->close();foreach($sessions as$other){$r=$this->open($backend,$other);self::assertSame(array_search($other,$sessions,true)<=array_search($id,$sessions,true)?null:$other,$r->get('n','MESSAGE'));self::assertSame('keep-'.$other,$r->get('n:other','MESSAGE'));$r->close();}}
    }
    #[DataProvider('backends')]
    public function testEveryOperationOnAClosedStoreFailsExplicitly(string $backend):void
    {
        $store=$this->open($backend);$store->set('n','k','keep');$store->close();
        foreach(['get'=>fn()=>$store->get('n','k'),'set'=>fn()=>$store->set('n','k','bad'),'delete'=>fn()=>$store->delete('n','k'),'entries'=>fn()=>$store->entries('n'),'transaction'=>fn()=>$store->transaction(static fn()=>null)]as$name=>$call){
            try{$call();self::fail($name.' reused a closed backend');}catch(\LogicException$error){self::assertStringContainsString('closed',strtolower($error->getMessage()));}
        }
        self::assertSame('keep',$this->open($backend)->get('n','k'));
    }
    #[DataProvider('backends')]
    public function testCloseDuringTransactionFailsWithoutLosingTheCommitOrRollback(string $backend):void
    {
        $store=$this->open($backend);$store->set('ratchet','peer','before');
        try{$store->transaction(static function(KeyValueStore$s):void{$s->set('ratchet','peer','uncommitted');$s->set('outbox','MESSAGE','uncommitted');$s->close();});self::fail('Closed during a transaction');}catch(\LogicException$error){self::assertStringContainsString('transaction',$error->getMessage());}
        self::assertSame('before',$store->get('ratchet','peer'));self::assertNull($store->get('outbox','MESSAGE'));
        $store->transaction(static function(KeyValueStore$s):void{$s->set('ratchet','peer','after');$s->set('outbox','MESSAGE','ciphertext');});$store->close();
        $reopened=$this->open($backend);self::assertSame('after',$reopened->get('ratchet','peer'));self::assertSame('ciphertext',$reopened->get('outbox','MESSAGE'));
    }
}
