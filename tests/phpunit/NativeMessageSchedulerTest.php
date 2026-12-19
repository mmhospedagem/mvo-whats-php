<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Auth\CredentialStore;
use MVO\Message\{MessageService,NativeScheduledContent};
use MVO\Media\MediaTransfer;
use MVO\Protocol\{BinaryData,BinaryNode,SchemaCodec};
use MVO\Service\{MessageScheduleConflict,NativeMessageScheduler};
use MVO\Signal\{SignalProtocol,SignalStore};
use MVO\Testing\FakeProtocol;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeMessageSchedulerTest extends TestCase
{
    private const TO='5511999999999@s.whatsapp.net';
    public static function chatsAndContent():iterable
    {
        foreach([self::TO,'456@lid','120363123456@g.us']as$to)foreach(['text','image','video']as$type)yield $to.'-'.$type=>[$to,$type];
    }

    #[DataProvider('chatsAndContent')]
    public function testNativeEnvelopeDecryptsAfterSignalAndCancellationUsesExactKey(string $to,string $type):void
    {
        $credentials=CredentialStore::fresh();$credentials['registered']=true;$credentials['meJid']='5511000000000:5@s.whatsapp.net';$credentials['serverHasPreKeys']=true;
        $credentials['signedIdentity']=['details'=>'fixture','accountSignatureKey'=>random_bytes(32),'accountSignature'=>random_bytes(64),'deviceSignature'=>random_bytes(64)];
        $server=new FakeProtocol();$server->registerClient($credentials);$peer=$server->createPeer(str_ends_with($to,'@g.us')?self::TO:$to);$own=$server->createPeer('5511000000000@s.whatsapp.net');
        if(str_ends_with($to,'@g.us'))$server->createGroup($to,'Schedules',['5511000000000@s.whatsapp.net',self::TO]);
        $store=new SignalStore(':memory:');$nodes=[];$events=[];$uploads=0;$beforeWrites=[];
        $transfer=new MediaTransfer(static fn():BinaryNode=>new BinaryNode('iq',['type'=>'result'],[new BinaryNode('media_conn',['auth'=>'fixture','ttl'=>'3600'],[new BinaryNode('host',['hostname'=>'mmg.whatsapp.net'])])]),static function()use(&$uploads):array{++$uploads;return ['status'=>200,'body'=>'{"url":"https://mmg.whatsapp.net/native","direct_path":"/native"}'];});
        $messages=new MessageService(new SignalProtocol($store,$credentials),$store,static fn():array=>$credentials,static function():void{},
            function(BinaryNode $node,float $timeout)use($server,$credentials,&$nodes,&$beforeWrites,$store):BinaryNode{
                if($node->tag==='message'){$nodes[]=$node;$rows=$store->entries('native-message-schedules-v1');$beforeWrites[]=BinaryData::decode(array_values($rows)[0]);}
                return $server->dispatch($node,$credentials['meJid'])[0];
            },static function():void{},function(string $event,array $data)use(&$events):void{$events[]=[$event,$data];},$transfer);
        try{
            $scheduler=$messages->nativeSchedules();$at=time()+3600;$content=$type==='text'?['type'=>'text','text'=>'Mensagem futura']:['type'=>$type,'media'=>['bytes'=>'fixture media'],'mimetype'=>$type==='image'?'image/jpeg':'video/mp4','caption'=>'Mensagem futura'];
            $row=$scheduler->schedule($to,$content,$at,'stable');self::assertSame('scheduled',$row['state']);self::assertSame('whatsapp_native',$row['engine']);self::assertSame('publishing',$beforeWrites[0]['state']);self::assertSame($row['messageId'],$beforeWrites[0]['messageId']);self::assertSame($row['revealKeyId'],$beforeWrites[0]['revealKeyId']);
            $envelope=$peer->messages()[0]['proto'];$sealed=$envelope['conditionalRevealMessage'];$meta=$nodes[0]->child('meta');
            self::assertSame('scheduled_message',$meta->attrs['type']);self::assertSame((string)$at,$meta->attrs['st']);self::assertSame($row['revealKeyId'],$meta->child('key')->attrs['rkid']);
            self::assertSame(32,strlen($meta->child('key')->content));self::assertSame(12,strlen($sealed['encIv']));
            $cipher=$sealed['encPayload'];$plain=openssl_decrypt(substr($cipher,0,-16),'aes-256-gcm',$meta->child('key')->content,OPENSSL_RAW_DATA,$sealed['encIv'],substr($cipher,-16));self::assertIsString($plain);
            $inner=SchemaCodec::decode('Message',$plain);self::assertSame($inner['messageContextInfo']['messageSecret'],$envelope['messageContextInfo']['messageSecret']);
            self::assertArrayHasKey(match($type){'text'=>'extendedTextMessage','image'=>'imageMessage','video'=>'videoMessage'},$inner);
            self::assertSame($type==='text'?'text':'media',$nodes[0]->attrs['type']);
            self::assertSame($row,$scheduler->schedule($to,$content,$at,'stable'));self::assertCount(1,$nodes);self::assertSame($type==='text'?0:1,$uploads);
            self::assertSame($row['messageId'],$messages->retryMessage($row['messageId'])['id']);self::assertCount(1,$nodes);
            $cancel=$scheduler->cancel('stable');self::assertSame('canceled',$cancel['state']);self::assertCount(2,$nodes);self::assertSame('canceling',$beforeWrites[1]['state']);self::assertSame($cancel['cancelMessageId'],$beforeWrites[1]['cancelMessageId']);
            $cancelMeta=$nodes[1]->child('meta');self::assertArrayNotHasKey('st',$cancelMeta->attrs);self::assertNull($cancelMeta->child('key')->content);self::assertSame($row['revealKeyId'],$cancelMeta->child('key')->attrs['rkid']);self::assertSame('7',$nodes[1]->attrs['edit']);
            $received=array_column($peer->messages(),null,'id');$protocol=$received[$cancel['cancelMessageId']]['proto']['protocolMessage'];self::assertSame(32,$protocol['type']);self::assertSame($row['messageId'],$protocol['key']['id']);self::assertTrue($protocol['key']['fromMe']);
            if(str_ends_with($to,'@g.us'))self::assertSame('5511000000000@s.whatsapp.net',$protocol['key']['participant']);
            self::assertSame($cancel,$scheduler->cancel('stable'));self::assertCount(2,$nodes);
            self::assertCount(2,array_filter($events,static fn(array $e):bool=>$e[0]==='native_message_schedule'));
            self::assertStringNotContainsString('fixture media',json_encode($scheduler->list()));
            foreach($server->drainOutbound($credentials['meJid'])as$node)$messages->handleNode($node); // Early capsule receipts do not prove timed delivery.
            self::assertSame('server_ack',$messages->getMessageStatus($row['messageId'])['status']);
            $peer->sendRetryReceipt($credentials['meJid'],$row['messageId']);foreach($server->drainOutbound($credentials['meJid'])as$node)$messages->handleNode($node);
            $messages->drainPending();self::assertCount(3,$nodes);self::assertNull($nodes[2]->child('meta'),'A device retry must not register another schedule');
            self::assertSame('hide',$nodes[2]->child('enc')->attrs['decrypt-fail']);self::assertSame($row['messageId'],$nodes[2]->attrs['id']);
        }finally{$store->close();$peer->close();$own->close();}
    }

    public static function invalid():iterable
    {
        $base=['type'=>'text','text'=>'x'];
        yield 'too soon'=>[self::TO,$base,599];yield 'milliseconds'=>[self::TO,$base,1796300000000];yield 'too late'=>[self::TO,$base,1209601];
        foreach(['status@broadcast','123@newsletter','1@bot','13135550002@s.whatsapp.net','1:3@s.whatsapp.net']as$to)yield $to=>[$to,$base,3600];
        foreach(['poll','audio','sticker','raw','revoke']as$type)yield $type=>[self::TO,['type'=>$type],3600];
        yield 'view once'=>[self::TO,$base+['viewOnce'=>true],3600];yield 'edit'=>[self::TO,$base+['edit'=>[]],3600];
    }
    #[DataProvider('invalid')]
    public function testInvalidScheduleIsRejectedBeforePersistenceResolutionOrUpload(string $to,array $content,int $delay):void
    {
        $store=new SignalStore(':memory:');$unreachable=static function():never{throw new \RuntimeException('Must not run');};
        $s=new NativeMessageScheduler($store,$unreachable,$unreachable,$unreachable,$unreachable,clock:static fn():int=>100000);
        try{$s->schedule($to,$content,100000+$delay);self::fail('Accepted invalid native schedule');}catch(\InvalidArgumentException){self::assertSame([],$store->entries('native-message-schedules-v1'));}finally{$store->close();}
    }

    public function testTimeoutRejectionCrashAndCancellationNeverReplayAndCanReconcileLateAck():void
    {
        $store=new SignalStore(':memory:');$wire=[];$sent=0;$canceled=0;$now=time();
        $factory=function()use($store,&$wire,&$sent,&$canceled,$now):NativeMessageScheduler{return new NativeMessageScheduler($store,
            function(string $to,array $content,array $options)use(&$wire,&$sent):never{++$sent;$wire[$options['messageId']]=['status'=>'unknown','to'=>$to];throw new \RuntimeException('timeout');},
            function(string $to,array $options)use(&$wire,&$canceled):never{++$canceled;$wire[$options['messageId']]=['status'=>'unknown'];throw new \RuntimeException('timeout');},
            static function(string $id)use(&$wire):?array{return $wire[$id]??null;},static fn(string $to):string=>$to,clock:static fn():int=>$now);};
        try{
            $s=$factory();$row=$s->schedule(self::TO,['type'=>'text','text'=>'x'],$now+3600,'one');self::assertSame('unknown',$row['state']);self::assertSame($row,$factory()->schedule(self::TO,['type'=>'text','text'=>'x'],$now+3600,'one'));self::assertSame(1,$sent);
            try{$s->schedule(self::TO,['type'=>'text','text'=>'different'],$now+3600,'one');self::fail('ID conflict accepted');}catch(MessageScheduleConflict){}
            $wire[$row['messageId']]['status']='server_ack';self::assertSame('scheduled',$factory()->get('one')['state']);
            $cancel=$s->cancel('one');self::assertSame('cancel_unknown',$cancel['state']);self::assertSame($cancel,$factory()->cancel('one'));self::assertSame(1,$canceled);
            $wire[$cancel['cancelMessageId']]['status']='server_ack';self::assertSame('canceled',$factory()->get('one')['state']);
            $row=$s->schedule(self::TO,['type'=>'text','text'=>'x'],$now+3600,'reject');$wire[$row['messageId']]=['status'=>'rejected','serverCode'=>'419'];self::assertSame('failed',$s->get('reject')['state']);self::assertSame('419',$s->get('reject')['failure']['serverCode']);
            $crash=BinaryData::decode($store->get('native-message-schedules-v1','reject'));$crash['id']='crash';$crash['state']='publishing';$crash['messageId']='NO_OUTBOX';$store->set('native-message-schedules-v1','crash',BinaryData::encode($crash));self::assertSame('unknown',$factory()->get('crash')['state']);
        }finally{$store->close();}
    }

    public function testQuotaGuardAndSessionIsolation():void
    {
        $store=new SignalStore(':memory:');$other=new SignalStore(':memory:');$at=time()+3600;$status=[];$attempt=0;
        $publish=function(string $to,array $content,array $options)use(&$status,&$attempt):array{++$attempt;return $status[$options['messageId']]=['status'=>'server_ack'];};
        $read=static function(string $id)use(&$status):?array{return $status[$id]??null;};$s=new NativeMessageScheduler($store,$publish,$publish,$read,static fn(string $to):string=>$to);
        try{for($i=0;$i<30;++$i)$s->schedule(self::TO,['type'=>'text','text'=>'x'],$at,'id-'.$i);
            try{$s->schedule(self::TO,['type'=>'text','text'=>'x'],$at,'overflow');self::fail('Quota bypass');}catch(\LengthException){self::assertSame(30,$attempt);}
            self::assertNull((new NativeMessageScheduler($other,$publish,$publish,$read,static fn(string $to):string=>$to))->get('id-0'));
            $guarded=new NativeMessageScheduler($store,$publish,$publish,$read,static fn(string $to):string=>$to,static function():never{throw new \LogicException('Access denied');});
            try{$guarded->cancel('id-0');self::fail('Guard bypass');}catch(\LogicException){self::assertSame(30,$attempt);}
        }finally{$store->close();$other->close();}
    }

    public function testActualSignalPublicationWithLostAckCannotReplayCreationOrCancellation():void
    {
        $c=CredentialStore::fresh();$c['registered']=true;$c['meJid']='5511000000000:5@s.whatsapp.net';$c['serverHasPreKeys']=true;
        $c['signedIdentity']=['details'=>'fixture','accountSignatureKey'=>random_bytes(32),'accountSignature'=>random_bytes(64),'deviceSignature'=>random_bytes(64)];
        $server=new FakeProtocol();$server->registerClient($c);$peer=$server->createPeer(self::TO);$store=new SignalStore(':memory:');$writes=0;
        $service=new MessageService(new SignalProtocol($store,$c),$store,static fn():array=>$c,static function():void{},
            function(BinaryNode $node,float $timeout)use($server,$c,&$writes):BinaryNode{
                $reply=$server->dispatch($node,$c['meJid'])[0];if($node->tag==='message'){++$writes;throw new \RuntimeException('ACK lost after accepted write');}return $reply;
            },static function():void{},static function():void{});
        try{
            $s=$service->nativeSchedules();$at=time()+3600;$content=['type'=>'text','text'=>'Do not duplicate'];$row=$s->schedule(self::TO,$content,$at,'timeout');self::assertSame('unknown',$row['state']);self::assertCount(1,$peer->messages());
            self::assertSame($row,$service->nativeSchedules()->schedule(self::TO,$content,$at,'timeout'));self::assertSame(1,$writes);
            try{$service->retryMessage($row['messageId']);self::fail('Native timeout was replayed');}catch(\LogicException){self::assertSame(1,$writes);}
            $service->handleNode(new BinaryNode('ack',['class'=>'receipt','id'=>$row['messageId']]));self::assertSame('unknown',$s->get('timeout')['state']);
            $service->handleNode(new BinaryNode('ack',['class'=>'message','id'=>$row['messageId']]));self::assertSame('scheduled',$s->get('timeout')['state']);
            $cancel=$s->cancel('timeout');self::assertSame('cancel_unknown',$cancel['state']);self::assertSame(2,$writes);self::assertSame($cancel,$service->nativeSchedules()->cancel('timeout'));self::assertSame(2,$writes);
            try{$service->retryMessage($cancel['cancelMessageId']);self::fail('Native cancellation timeout was replayed');}catch(\LogicException){self::assertSame(2,$writes);}
            $service->handleNode(new BinaryNode('ack',['class'=>'message','id'=>$cancel['cancelMessageId']]));self::assertSame('canceled',$s->get('timeout')['state']);self::assertSame(2,$writes);
        }finally{$store->close();$peer->close();}
    }
}
