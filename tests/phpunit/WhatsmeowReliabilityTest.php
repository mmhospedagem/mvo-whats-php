<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\AppState\AppStateService;
use MVO\Media\{MediaCrypto,MediaIntegrityException,MediaTransfer};
use MVO\Protocol\BinaryNode;
use MVO\Signal\SignalStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WhatsmeowReliabilityTest extends TestCase
{
    public function testServerBackoffSurvivesRestartAndDoesNotBlockOtherCollections():void
    {
        $store=new SignalStore(':memory:');$now=1000;$calls=[];$refuse=true;
        $query=function(BinaryNode $iq)use(&$calls,&$refuse):BinaryNode{
            $names=array_map(static fn(BinaryNode $n):string=>$n->attrs['name'],$iq->child('sync')->content);$calls[]=$names;$collections=[];
            foreach($names as$name)$collections[]=$refuse&&$name==='regular'?new BinaryNode('collection',['name'=>$name,'type'=>'error'],[new BinaryNode('error',['code'=>'429','text'=>'rate-overlimit','backoff'=>'120'])]):new BinaryNode('collection',['name'=>$name,'version'=>'0']);
            return new BinaryNode('iq',['type'=>'result'],[new BinaryNode('sync',[],$collections)]);
        };
        $clock=static function()use(&$now):int{return $now;};
        try{
            $a=new AppStateService($store,$query,clock:$clock);$a->enqueue([['collection'=>'regular_high','operation'=>'set','index'=>'["test"]','version'=>1,'value'=>['timestamp'=>1000]]]);$pending=$a->pendingMutations();
            $result=$a->sync(['regular']);self::assertSame('rate_limited',$result['collections'][0]['state']);self::assertSame(1120,$result['collections'][0]['retryAt']);self::assertSame($pending,$a->pendingMutations());self::assertTrue($a->needsSync());
            $a->requestSync();$a->sync(['regular']);self::assertCount(1,$calls);
            $b=new AppStateService($store,$query,clock:$clock);self::assertSame([['collection'=>'regular','retryAt'=>1120,'retryAfterSeconds'=>120]],$b->backoffStatus());
            $b->sync(['regular','critical_unblock_low']);self::assertSame(['critical_unblock_low'],$calls[1]);self::assertSame($pending,$b->pendingMutations());
            $now=1120;$refuse=false;$b->sync(['regular']);self::assertCount(3,$calls);self::assertSame([],$b->backoffStatus());
        }finally{$store->close();}
    }
    public function testIqLevelBackoffIsAppliedOnlyToCollectionsInThatRequest():void
    {
        $store=new SignalStore(':memory:');$calls=0;
        try{$s=new AppStateService($store,static function()use(&$calls):BinaryNode{++$calls;return new BinaryNode('iq',['type'=>'error'],[new BinaryNode('error',['code'=>'429','backoff'=>'60'])]);},clock:static fn():int=>1000);
            self::assertSame('rate_limited',$s->sync(['regular_low'])['collections'][0]['state']);$s->sync(['regular_low']);self::assertSame(1,$calls);self::assertSame('regular_low',$s->backoffStatus()[0]['collection']);self::assertCount(1,$s->backoffStatus());
        }finally{$store->close();}
    }
    public static function corruption():iterable{yield 'encrypted hash'=>['encrypted'];yield 'MAC'=>['mac'];yield 'plaintext hash'=>['plain'];yield 'plaintext length'=>['length'];yield 'truncated ciphertext'=>['truncated'];}
    #[DataProvider('corruption')]
    public function testIntegrityFailureStopsFailoverAndPreservesExistingFile(string $mode):void
    {
        $data=MediaCrypto::encrypt('PRIVATE_MEDIA','image',str_repeat('k',32));$body=$data['body'];$descriptor=['mediaType'=>'image','mediaKey'=>$data['mediaKey'],'url'=>'https://mmg.whatsapp.net/first','directPath'=>'/second'];
        if($mode==='encrypted')$descriptor['fileEncSha256']=str_repeat('x',32);
        elseif($mode==='plain')$descriptor['fileSha256']=str_repeat('x',32);
        elseif($mode==='length')$descriptor['fileLength']=strlen('PRIVATE_MEDIA')+1;
        elseif($mode==='truncated')$body=substr($body,0,-1);
        else $body[strlen($body)-1]=$body[strlen($body)-1]^"\x01";
        $calls=0;$media=new MediaTransfer(static fn():never=>throw new \LogicException('No upload expected'),static function()use(&$calls,$body):array{++$calls;return ['status'=>200,'body'=>$body];});
        $path=tempnam(sys_get_temp_dir(),'mvo-integrity-');file_put_contents($path,'KEEP_EXISTING');
        try{try{$media->downloadStream($descriptor,$path);self::fail('Corrupt media was accepted');}catch(MediaIntegrityException){self::assertSame(1,$calls);self::assertSame('KEEP_EXISTING',file_get_contents($path));}$calls=0;try{$media->download($descriptor,$path);self::fail('Corrupt buffered media was accepted');}catch(MediaIntegrityException){self::assertSame(1,$calls);self::assertSame('KEEP_EXISTING',file_get_contents($path));}}
        finally{unlink($path);}
    }
    public function testTransientHttpFailureStillUsesAlternateHostAndAuthenticatesTheResult():void
    {
        $data=MediaCrypto::encrypt('verified','document',str_repeat('k',32));$calls=0;
        $media=new MediaTransfer(static fn():never=>throw new \LogicException('No upload expected'),static function()use(&$calls,$data):array{return ++$calls===1?['status'=>503,'body'=>'unavailable']:['status'=>200,'body'=>$data['body']];});
        $path=tempnam(sys_get_temp_dir(),'mvo-failover-');
        try{$media->downloadStream($data+['mediaType'=>'document','url'=>'https://mmg.whatsapp.net/first','directPath'=>'/alternate'],$path);self::assertSame('verified',file_get_contents($path));self::assertSame(2,$calls);}finally{unlink($path);}
    }
    public static function uploads():iterable{yield ['buffer'];yield ['stream'];yield ['newsletter'];}
    #[DataProvider('uploads')]
    public function testUploadFailureIncludesBoundedDiagnosticsWithoutServerSecrets(string $mode):void
    {
        $calls=0;$query=static fn():BinaryNode=>new BinaryNode('iq',['type'=>'result'],[new BinaryNode('media_conn',['auth'=>'AUTH_PRIVATE','ttl'=>'60'],[new BinaryNode('host',['hostname'=>'mmg.whatsapp.net'])])]);
        $media=new MediaTransfer($query,static function()use(&$calls):array{++$calls;return ['status'=>502,'body'=>json_encode(['error'=>['code'=>987,'message'=>'PRIVATE_OTP auth=TOKEN_PRIVATE https://secret/']],JSON_THROW_ON_ERROR)];});
        $stream=fopen('php://temp','w+b');fwrite($stream,'upload');rewind($stream);
        try{
            try{match($mode){'buffer'=>$media->upload('upload','document'),'stream'=>$media->uploadStream($stream,'document'),default=>$media->uploadNewsletter('upload','document')};self::fail('HTTP failure accepted');}
            catch(\RuntimeException $error){$cause=$error;while($cause->getPrevious()!==null)$cause=$cause->getPrevious();self::assertInstanceOf(\MVO\Media\MediaUploadException::class,$cause);self::assertSame(502,$cause->httpStatus);self::assertSame('mmg.whatsapp.net',$cause->host);self::assertSame(987,$cause->serverCode);self::assertLessThan(250,strlen($cause->getMessage()));self::assertStringNotContainsString('PRIVATE',$error->getMessage());self::assertSame(1,$calls);}
            $large=new \MVO\Media\MediaUploadException(503,'mmg.whatsapp.net',str_repeat('PRIVATE',10000));self::assertTrue($large->bodyTruncated);self::assertNull($large->serverCode);self::assertLessThan(180,strlen($large->getMessage()));
        }finally{fclose($stream);}
    }
    public function testCommunityDefaultsIncludeGeneralChatAndPreserveExplicitOptOut():void
    {
        $sent=[];$services=new \MVO\Service\Services(static function(BinaryNode $node)use(&$sent):BinaryNode{$sent[]=$node;return new BinaryNode('iq',['type'=>'result'],[new BinaryNode('group',['id'=>'100-200@g.us','subject'=>'community'])]);},static function():void{},static fn():array=>[]);
        $services->group()->createCommunity('community');$create=$sent[0]->child('create');self::assertNotNull($create->child('parent'));self::assertNotNull($create->child('create_general_chat'));
        foreach(['member_add_mode','ephemeral','membership_approval_mode','member_share_group_history_mode']as$tag)self::assertNull($create->child($tag));
        $services->group()->createCommunity('community',['createGeneralChat'=>false]);self::assertNull($sent[1]->child('create')->child('create_general_chat'));
        $services->group()->createGroup('plain',[]);self::assertNull($sent[2]->child('create')->child('create_general_chat'));self::assertNull($sent[2]->child('create')->child('parent'));
    }
    public function testCallRosterPreservesValidatedUsernamesAndPhoneAlternatives():void
    {
        $roster=\MVO\Voip\GroupCallState::readRoster(new BinaryNode('group_info',['media'=>'audio','connected_limit'=>'8'],[
            new BinaryNode('user',['jid'=>'100@lid','username'=>'cliente.exemplo','user_pn'=>'5511999999999@s.whatsapp.net'],[new BinaryNode('device',['jid'=>'100:2@lid'])]),
            new BinaryNode('user',['jid'=>'200@lid','username'=>'cliente:1234','user_pn'=>'100@g.us'],[new BinaryNode('device',['jid'=>'200:2@lid'])]),
        ]));
        $state=new \MVO\Voip\GroupCallState('call',$roster);$rows=$state->participants();self::assertSame('cliente.exemplo',$rows[0]['username']);self::assertSame('5511999999999@s.whatsapp.net',$rows[0]['phoneNumber']);self::assertArrayNotHasKey('username',$rows[1]);self::assertArrayNotHasKey('phoneNumber',$rows[1]);
    }
}
