<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Protocol\BinaryNode;
use MVO\Voip\{CallMediaEngine,DataChannel,GroupCallState,GroupMediaSession,MediaSession,OpusCodec,RelayPool,RelayTransport,Rtp,SendBacklog,WebRtcRelay};
use PHPUnit\Framework\TestCase;

final class CallMediaCongestionTest extends TestCase
{
    private const KEY="\0\0\0\1\x65abcdefghijk";
    private const DELTA="\0\0\0\1\x41abc";

    private function codec():OpusCodec
    {
        if(!extension_loaded('FFI') || !is_file(OpusCodec::defaultLibrary()))self::markTestSkipped('Install the optional native Opus codec');
        return new OpusCodec();
    }

    public function testCongestionDropsWholeAccessUnitsBeforeEncryptionAndKeepsAudioFlowing():void
    {
        $backlog=0;$protected=0;$sent=[];
        $engine=new CallMediaEngine($this->codec(),function($payload,$timestamp,$pt,$slot,$marker)use(&$protected){return Rtp::encode($payload,77+$slot,$protected++,$timestamp,$pt,$marker);},function($packet)use(&$sent){$sent[]=$packet;},static function(){},['maxPayload'=>5,'sendBacklog'=>static function()use(&$backlog){return $backlog;}]);
        try {
            self::assertGreaterThan(1,count($engine->sendVideoAnnexB(self::KEY,9000)));
            $backlog=15000;self::assertCount(1,$engine->sendVideoAnnexB(self::DELTA,18000));
            $before=$protected;$packets=count($sent);$backlog=15001;
            self::assertSame([],$engine->sendVideoAnnexB(self::DELTA,27000));
            self::assertSame([],$engine->sendVideoAnnexB(self::KEY,36000));
            self::assertSame($before,$protected,'A refused access unit cannot advance SRTP');
            self::assertCount($packets,$sent,'No fragment of a refused frame may escape');
            self::assertCount(1,$engine->sendAudioPcm(array_fill(0,960,0.1)));
            $backlog=0;self::assertSame([],$engine->sendVideoAnnexB(self::DELTA,45000));
            self::assertGreaterThan(1,count($engine->sendVideoAnnexB(self::KEY,54000)));
            self::assertCount(1,$engine->sendVideoAnnexB(self::DELTA,63000));
            self::assertSame(2,$engine->stats()['videoFramesShed']);
        } finally { $engine->close(); }
    }

    public function testInvalidBacklogCannotAdvanceTheCipherAndDisabledVideoDoesNotReadIt():void
    {
        $reads=0;$backlog=-1;
        $engine=new CallMediaEngine($this->codec(),static fn()=>throw new \LogicException('Must not encrypt'),static function(){},static function(){},['sendBacklog'=>static function()use(&$reads,&$backlog){++$reads;return $backlog;}]);
        try {
            $engine->setVideoEnabled(false);self::assertSame([],$engine->sendVideoAnnexB(self::KEY));self::assertSame(0,$reads);
            $engine->setVideoEnabled(true);self::assertSame([],$engine->sendVideoAnnexB(''));self::assertSame(0,$reads);
            foreach([-1,1.5,'15001'] as $backlog) {
                try { $engine->sendVideoAnnexB(self::KEY);self::fail('Invalid queue measurement accepted'); }
                catch(\UnexpectedValueException $error){self::assertStringContainsString('non-negative integer',$error->getMessage());}
            }
            self::assertSame(0,$engine->stats()['videoFramesShed']);
        } finally { $engine->close(); }
    }

    public function testBacklogReaderMayCloseTheEngineWithoutContinuingToEncrypt():void
    {
        $engine=null;
        $engine=new CallMediaEngine($this->codec(),static fn()=>throw new \LogicException('Closed engine encrypted'),static function(){},static function(){},['sendBacklog'=>static function()use(&$engine){$engine->close();return 0;}]);
        self::assertSame([],$engine->sendVideoAnnexB(self::KEY));
    }

    private static function descriptor(int $port):array
    {
        return ['ip'=>'127.0.0.1','port'=>$port,'key'=>str_repeat('k',32),'token'=>'token','transport'=>'webrtc'];
    }

    public function testBacklogUsesTheCurrentRelayOnFirstSendFailoverAndNewGeneration():void
    {
        $legs=[];$pool=new RelayPool([self::descriptor(1001),self::descriptor(1002)],static function($descriptor)use(&$legs){return $legs[$descriptor['port']]=new CongestionRelay();},static fn()=>100.0);
        try {
            $pool->connect([1],[2]);$legs[1001]->backlog=16000;$legs[1002]->backlog=300;
            self::assertSame(16000,$pool->sendBacklog());$pool->send('first');self::assertSame(['first'],$legs[1001]->sent);
            $legs[1001]->open=false;
            self::assertSame(300,$pool->sendBacklog());$pool->send('failover');self::assertSame(['failover'],$legs[1002]->sent);
            $pool->configure([self::descriptor(1003)]);$legs[1003]->backlog=27000;
            self::assertSame(27000,$pool->sendBacklog());$pool->send('new');self::assertSame(['new'],$legs[1003]->sent);
            $legs[1003]->open=false;$legs[1002]->open=false;self::assertSame(0,$pool->sendBacklog());
        } finally { $pool->close(); }
    }

    public function testWebRtcRelayReadsTheChannelQueueAndReturnsZeroWhenClosed():void
    {
        $channel=new CongestionChannel();$relay=new WebRtcRelay(self::descriptor(3480),static fn()=>$channel);
        self::assertSame(0,$relay->sendBacklog());
        try { $relay->connect([1],[2]);$channel->backlog=16001;self::assertSame(16001,$relay->sendBacklog()); }
        finally { $relay->close(); }
        self::assertSame(0,$relay->sendBacklog());
    }

    public function testIndividualAndGroupSessionsWireRelayBacklogIntoTheirMediaEngines():void
    {
        $key=str_repeat('k',32);$leg=new CongestionRelay();$session=new MediaSession('INDIVIDUAL',$key,'111:1@lid','222:2@lid');
        $roster=new GroupCallState('GROUP');$roster->applyRoster(new BinaryNode('group_info',['media'=>'video','transaction-id'=>'1','connected_limit'=>'32'],[
            new BinaryNode('user',['jid'=>'111@lid','state'=>'connected'],[new BinaryNode('device',['jid'=>'111:1@lid','pid'=>'0'])]),
            new BinaryNode('user',['jid'=>'222@lid','state'=>'connected'],[new BinaryNode('device',['jid'=>'222:2@lid','pid'=>'1'])]),
        ]),'GROUP@call','111:1@lid');
        $group=new GroupMediaSession('GROUP','111:1@lid',$roster);$group->setVideoCoverage(true);$group->rotateKey($key,1);$groupLeg=new CongestionRelay();
        try {
            $session->connectTransport($leg);$session->setVideoEnabled(true);$group->connectTransport($groupLeg);
            foreach([[$session,$leg],[$group,$groupLeg]] as [$media,$relay]) {
                $engine=$media->mediaEngine($this->codec());self::assertNotEmpty($engine->sendVideoAnnexB(self::KEY,9000));$before=count($relay->sent);
                $relay->backlog=15001;self::assertSame([],$engine->sendVideoAnnexB(self::KEY,18000));self::assertCount($before,$relay->sent);
                $relay->backlog=0;self::assertSame([],$engine->sendVideoAnnexB(self::DELTA,27000));self::assertNotEmpty($engine->sendVideoAnnexB(self::KEY,36000));
                self::assertSame(1,$engine->stats()['videoFramesShed']);
            }
        } finally { $session->close();$group->close(); }
    }
}

final class CongestionRelay implements RelayTransport,SendBacklog
{
    public int $backlog=0;public bool $open=true;public array $sent=[];
    public function connect(array $selfSsrcs,array $peerSsrcs=[]):void {}
    public function send(string $packet):void {$this->sent[]=$packet;}
    public function sendBacklog():int {return $this->backlog;}
    public function receive(float $timeout=0.0):?string {return null;}
    public function tick():void {}
    public function close():void {$this->open=false;}
    public function reregister():void {}
    public function updateSubscriptions(array $selfSsrcs,array $peerSsrcs,?string $streamDescriptor=null,?string $rxSubscriptions=null):void {}
    public function metrics():array {return ['open'=>$this->open,'allocated'=>true,'lastPongAt'=>100.0,'openedAt'=>100.0,'rttMs'=>10];}
}

final class CongestionChannel implements DataChannel,SendBacklog
{
    public int $backlog=0;
    public function createOffer():void {}
    public function localDescription(bool $waitForCandidates=false,float $timeout=5.0):string {return "v=0\r\na=ice-ufrag:local\r\na=ice-pwd:password\r\na=fingerprint:sha-256 AA:BB\r\na=setup:actpass\r\n";}
    public function setRemoteDescription(string $sdp,string $type='answer'):void {}
    public function isOpen():bool {return true;}
    public function state():string {return 'connected';}
    public function send(string $bytes):void {}
    public function sendBacklog():int {return $this->backlog;}
    public function receive(float $timeout=0.0):?string {return null;}
    public function close():void {}
}
