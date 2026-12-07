<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Auth\CredentialStore;
use MVO\Message\MessageService;
use MVO\Protocol\BinaryNode;
use MVO\Service\{IdentityService,IncomingEvents,Services};
use MVO\Signal\{SignalProtocol,SignalStore};
use MVO\Testing\FakeProtocol;
use MVO\Transport\NodeSession;
use MVO\WaClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WhatsmeowIdentityEventsTest extends TestCase
{
    private static function change(array $attrs=[],array $ids=[]):BinaryNode{return new BinaryNode('notification',$attrs+['from'=>'s.whatsapp.net','id'=>'change-1','type'=>'contacts'],[new BinaryNode('modify',$ids+['old'=>'5511999999999@s.whatsapp.net','new'=>'5511888888888@s.whatsapp.net','old_lid'=>'100@lid','new_lid'=>'200@lid'])]);}
    public static function invalidChanges():iterable
    {
        yield 'peer origin'=>[['from'=>'3@s.whatsapp.net'],[]];yield 'missing id'=>[['id'=>''],[]];
        yield 'group new'=>[[],['new'=>'123@g.us']];yield 'wrong lid'=>[[],['new_lid'=>'200@s.whatsapp.net']];yield 'device'=>[[],['new'=>'5511888888888:2@s.whatsapp.net']];
    }
    #[DataProvider('invalidChanges')]
    public function testInvalidNumberChangeCannotBecomeAnIdentityEvent(array $attrs,array $ids):void{self::assertSame([],IncomingEvents::parse(self::change($attrs,$ids)));}
    public function testNumberAndUsernameNotificationsAreValidatedAndExposeNoSecretProtocol():void
    {
        $event=IncomingEvents::parse(self::change())[0];self::assertSame('contact_number_changed',$event['event']);self::assertSame('200@lid',$event['data']['newLidJid']);self::assertSame('5511999999999@s.whatsapp.net',$event['data']['oldPhoneJid']);
        $node=new BinaryNode('notification',['from'=>'s.whatsapp.net','id'=>'username-1','type'=>'mex'],[new BinaryNode('update',['op_name'=>'UsernameChangeNotification'],json_encode(['data'=>['xwa2_notify_username_on_change'=>['lid'=>'200@lid','username'=>'cliente.mvo']]],JSON_THROW_ON_ERROR))]);
        $events=IncomingEvents::parse($node);self::assertSame('contact_username_changed',$events[1]['event']);self::assertSame('cliente.mvo',$events[1]['data']['username']);self::assertSame('200@lid',$events[1]['data']['lidJid']);
        $events=IncomingEvents::parse(new BinaryNode($node->tag,['from'=>'200@lid','id'=>'spoof','type'=>'mex'],$node->content));self::assertCount(1,$events);self::assertSame('mex_notification',$events[0]['event']);
    }
    public function testGroupMembershipRequestsPreserveMultipleActionsAndLearnOnlyProvenAliases():void
    {
        $node=new BinaryNode('notification',['type'=>'w:gp2','from'=>'123@g.us','id'=>'requests','participant'=>'300@lid','participant_pn'=>'5511333333333@s.whatsapp.net','participant_username'=>'admin.mvo'],[
            new BinaryNode('created_membership_requests',['request_method'=>'invite_link'],[new BinaryNode('membership_approval_request',['jid'=>'100@lid','phone_number'=>'5511111111111@s.whatsapp.net','username'=>'cliente.mvo'])]),
            new BinaryNode('deleted_membership_requests',[],[new BinaryNode('participant',['jid'=>'200@lid','phone_number'=>'5511222222222@s.whatsapp.net'])]),
            new BinaryNode('revoked_membership_requests'),
        ]);
        $events=IncomingEvents::parse($node);self::assertCount(3,$events);self::assertSame('membership_requests_created',$events[0]['data']['action']);self::assertSame('invite_link',$events[0]['data']['requestMethod']);self::assertSame('admin.mvo',$events[0]['data']['authorUsername']);self::assertSame('300@lid',$events[2]['data']['participants'][0]['jid']);
        $store=new SignalStore(':memory:');$identity=new IdentityService($store);
        try{
            foreach($events as$event)$identity->observeParticipants($event['data']['participants']);
            self::assertSame('100@lid',$identity->resolveLid('5511111111111@s.whatsapp.net'));self::assertSame('200@lid',$identity->resolveLid('5511222222222@s.whatsapp.net'));
            self::assertSame('300@lid',$identity->resolveLid('5511333333333@s.whatsapp.net'));
            $identity->observeParticipants([['jid'=>'123@lid'],['jid'=>'100@lid','phoneNumber'=>'5511999999999@s.whatsapp.net'],['jid'=>'wrong','phone_number'=>'5511222222222@s.whatsapp.net']]);
            self::assertNull($identity->resolveLid('5511999999999@s.whatsapp.net'));self::assertSame('100@lid',$identity->resolveLid('5511111111111@s.whatsapp.net'));
            self::assertSame([],$store->entries('signal.sessions'));
        }finally{$store->close();}
    }
    public function testCorrelatedMembershipQueryRecordsMappingsWhilePreservingResponse():void
    {
        $row=['jid'=>'100@lid','phone_number'=>'5511111111111@s.whatsapp.net','request_time'=>'1000'];$store=new SignalStore(':memory:');
        $services=new Services(static fn():BinaryNode=>new BinaryNode('iq',['type'=>'result'],[new BinaryNode('membership_approval_requests',[],[new BinaryNode('membership_approval_request',$row)])]),static function():void{},static fn():array=>[]);
        try{$identity=new IdentityService($store);$services->configureIdentities($identity);self::assertSame([$row],$services->group()->queryMembershipApprovalRequests('123@g.us'));self::assertSame('100@lid',$identity->resolveLid('5511111111111@s.whatsapp.net'));}finally{$store->close();}
    }
    public function testClientDeduplicatesServerNumberChangeAcrossReconnectWithoutMovingIdentity():void
    {
        $root=sys_get_temp_dir().'/mvo-whatsmeow-events-'.bin2hex(random_bytes(6));$credentials=self::credentials();$store=new CredentialStore($root);$store->save($credentials);$store->close();
        $peer=new IdentityNotificationSession();$client=new WaClient(authDirectory:$root,automaticMaintenance:false,sessionFactory:static fn():NodeSession=>$peer);$events=[];
        $client->on('contact_number_changed',static function(array $data)use(&$events):void{$events[]=$data;});
        try{
            $client->connect();$peer->incoming[]=new BinaryNode('success');$client->poll(0);$peer->incoming=[self::change(),self::change()];$client->poll(0);$client->poll(0);self::assertCount(1,$events);
            $client->stop();$client->connect();$peer->incoming=[new BinaryNode('success'),self::change()];$client->poll(0);$client->poll(0);self::assertCount(1,$events);
            self::assertSame('5511888888888@s.whatsapp.net',$events[0]['newPhoneJid']);
        }finally{$client->stop();unset($client,$store);gc_collect_cycles();self::cleanup($root);}
    }
    public function testClientPassesIq429ToAppStateWithoutSendingAgainDuringCooldown():void
    {
        $root=sys_get_temp_dir().'/mvo-backoff-client-'.bin2hex(random_bytes(6));$credentials=self::credentials();$store=new CredentialStore($root);$store->save($credentials);$store->close();$peer=new IdentityNotificationSession();$peer->backoff=true;
        $client=new WaClient(authDirectory:$root,automaticMaintenance:false,sessionFactory:static fn():NodeSession=>$peer);
        try{$client->connect();$peer->incoming[]=new BinaryNode('success');$client->poll(0);$result=$client->chat()->sync(['regular']);self::assertSame('rate_limited',$result['collections'][0]['state']);self::assertSame(120,$result['collections'][0]['retryAfterSeconds']);$client->chat()->sync(['regular']);self::assertSame(1,$peer->appStateQueries);self::assertTrue($client->isConnected());}
        finally{$client->stop();unset($client,$store);gc_collect_cycles();self::cleanup($root);}
    }
    public function testParticipantHashWarningDoesNotReplayAndNextSendRedistributesKeys():void
    {
        $c=self::credentials();$server=new FakeProtocol();$server->registerClient($c);$peer=$server->createPeer('5511999999999@s.whatsapp.net');$server->createGroup('123@g.us','Interop',['5511000000000@s.whatsapp.net','5511999999999@s.whatsapp.net']);$store=new SignalStore(':memory:');$sent=[];$events=[];
        $messages=new MessageService(new SignalProtocol($store,$c),$store,static fn():array=>$c,static function():void{},function(BinaryNode $node,float $timeout)use($server,$c,&$sent):BinaryNode{
            $reply=$server->dispatch($node,$c['meJid'])[0];if($node->tag==='message'){$sent[]=$node;return new BinaryNode($reply->tag,$reply->attrs+['phash'=>count($sent)===1?'2:DIFFERENT':$node->attrs['phash']],$reply->content);}return $reply;
        },static function():void{},static function(string $event,array $data)use(&$events):void{$events[]=[$event,$data];});
        try{
            $first=$messages->sendMessage('123@g.us','First');self::assertSame('server_ack',$first['status']);self::assertTrue($first['participantHashMismatch']);self::assertCount(1,$sent);self::assertCount(1,$peer->messages());
            self::assertSame($first,$messages->retryMessage($first['id']));self::assertCount(1,$sent);self::assertCount(1,array_filter($events,static fn(array $e):bool=>$e[0]==='message_delivery_warning'));
            $second=$messages->sendMessage('123@g.us','Second');self::assertFalse($second['participantHashMismatch']);self::assertNotNull($sent[1]->child('participants'));self::assertCount(2,$peer->messages());
        }finally{$store->close();$peer->close();}
    }
    private static function credentials():array
    {
        $c=CredentialStore::fresh();$c['registered']=true;$c['meJid']='5511000000000:5@s.whatsapp.net';$c['serverHasPreKeys']=true;$c['signedIdentity']=['details'=>'fixture','accountSignatureKey'=>random_bytes(32),'accountSignature'=>random_bytes(64),'deviceSignature'=>random_bytes(64)];return $c;
    }
    private static function cleanup(string $path):void{if(!is_dir($path))return;foreach(new \FilesystemIterator($path,\FilesystemIterator::SKIP_DOTS)as$item){if($item->isDir())self::cleanup($item->getPathname());else unlink($item->getPathname());}rmdir($path);}
}
final class IdentityNotificationSession implements NodeSession
{
    public array $incoming=[];public bool $backoff=false;public int $appStateQueries=0;
    public function start(string $staticPrivate,string $staticPublic,string $clientPayload):string{return str_repeat('s',32);}
    public function sendNode(BinaryNode $node):void{if($node->tag!=='iq')return;if($this->backoff&&($node->attrs['xmlns']??null)==='w:sync:app:state'){++$this->appStateQueries;$this->incoming[]=new BinaryNode('iq',['type'=>'error','id'=>$node->attrs['id']],[new BinaryNode('error',['code'=>'429','backoff'=>'120'])]);}else $this->incoming[]=new BinaryNode('iq',['type'=>'result','id'=>$node->attrs['id']]);}
    public function receiveNode(float $timeoutSeconds=1.0):?BinaryNode{return array_shift($this->incoming);}
    public function close():void{$this->incoming=[];}
}
