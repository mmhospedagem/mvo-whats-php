<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Message\MessageCodec;
use MVO\Protocol\{BinaryNode,SchemaCodec};
use MVO\Voip\VoipService;
use PHPUnit\Framework\TestCase;

final class VoipVideoReadinessTest extends TestCase
{
    private float $now=1000.0;
    private array $events=[];

    private function service(?\Closure $decrypt=null):VoipService
    {
        return new VoipService(static fn()=>['meLid'=>'111:1@lid'],static fn($node)=>new BinaryNode('ack',['class'=>'call','id'=>$node->attrs['id']]),static function(){},static fn()=>['222:2@lid','222:3@lid'],static fn($devices,$plain)=>['nodes'=>array_map(static fn($jid)=>new BinaryNode('to',['jid'=>$jid],[new BinaryNode('enc',['type'=>'msg'],$plain)]),$devices),'deviceIdentity'=>null],$decrypt??static fn($from,$type,$cipher)=>$cipher,function($event,$data){$this->events[$event][]=$data;},fn()=>$this->now);
    }

    private function receive(VoipService $service,array $call,string $tag,string $from='222:2@lid',array $attrs=[],array $children=[]):void
    {
        $service->handleNode(new BinaryNode('call',['from'=>$from,'id'=>'SIGNAL-'.count($this->events)],[new BinaryNode($tag,['call-id'=>$call['callId'],'call-creator'=>$call['callCreator'],...$attrs],$children)]));
    }

    public function testTheAnsweringDevicesEarlyMuteSurvivesOtherRingingDevices():void
    {
        $service=$this->service();$call=$service->offer('222@lid',true);$id=$call['callId'];
        try {
            $this->receive($service,$call,'mute_v2',attrs:['mute-state'=>'1']);
            $this->receive($service,$call,'mute_v2','222:3@lid',['mute-state'=>'0']);
            $this->receive($service,$call,'accept');
            self::assertTrue($service->getCall($id)['videoSendHeld']);self::assertTrue($service->getCall($id)['peerAudioMuted']);
            $this->now=1000.149;$service->tick(false);self::assertTrue($service->getCall($id)['videoSendHeld']);
            $this->now=1000.151;$service->tick(false);self::assertFalse($service->getCall($id)['videoSendHeld']);
            self::assertSame('peer-ready',$this->events['voip_video_send_released'][0]['reason']);
            $this->receive($service,$call,'accept');self::assertFalse($service->getCall($id)['videoSendHeld'],'Duplicate accept must not rearm the hold');
            self::assertSame('connecting',$service->getCall($id)['state'],'Readiness does not prove authenticated peer media');
        } finally { $service->close(); }
    }

    public function testOtherDevicesOwnAccountAndMuteRequestsCannotReleaseVideo():void
    {
        $service=$this->service();$call=$service->offer('222@lid',true);$id=$call['callId'];
        try {
            $this->receive($service,$call,'mute_v2','222:3@lid',['mute-state'=>'0']);
            $this->receive($service,$call,'mute_v2','111:7@lid',['mute-state'=>'0']);
            $this->receive($service,$call,'mute_v2',attrs:['request-state'=>'1']);
            try { $this->receive($service,$call,'mute_v2','999:1@lid');self::fail('Unrelated account accepted'); }
            catch(\UnexpectedValueException){self::assertSame('offered',$service->getCall($id)['state']);}
            $this->receive($service,$call,'accept');
            $this->receive($service,$call,'mute_v2','222:3@lid',['mute-state'=>'0']);
            $this->now=1000.3;$service->tick(false);self::assertTrue($service->getCall($id)['videoSendHeld']);
            self::assertArrayNotHasKey('voip_video_send_released',$this->events);
            $this->now=1002.01;$service->tick(false);self::assertFalse($service->getCall($id)['videoSendHeld']);
            self::assertSame('timeout',$this->events['voip_video_send_released'][0]['reason']);
        } finally { $service->close(); }
    }

    public function testReadinessArrivingInsideAcceptDecryptionIsRetained():void
    {
        $service=null;$call=[];
        $service=$this->service(function($from,$type,$cipher)use(&$service,&$call){$this->receive($service,$call,'mute_v2',attrs:['mute-state'=>'0']);return $cipher;});
        $call=$service->offer('222@lid',true);
        try {
            $cipher=MessageCodec::pad(SchemaCodec::encode('Message',['call'=>['callKey'=>str_repeat('k',32)]]));
            $this->receive($service,$call,'accept',children:[new BinaryNode('enc',['type'=>'msg'],$cipher)]);
            $this->now=1000.151;$service->tick(false);
            self::assertFalse($service->getCall($call['callId'])['videoSendHeld']);
            self::assertSame('peer-ready',$this->events['voip_video_send_released'][0]['reason']);
        } finally { $service->close(); }
    }

    public function testAcceptUsesTheActualRelayParticipantAndLateReadinessStillWorks():void
    {
        $service=$this->service();$call=$service->offer('222@lid',true);$id=$call['callId'];
        try {
            $this->receive($service,$call,'mute_v2','222@lid',['mute-state'=>'0']);
            $this->receive($service,$call,'accept','222@lid',children:[new BinaryNode('relay',[],[new BinaryNode('participant',['jid'=>'222:2@lid','pid'=>'1'])])]);
            $this->now=1000.2;$service->tick(false);self::assertTrue($service->getCall($id)['videoSendHeld']);
            $this->receive($service,$call,'mute_v2',attrs:['mute-state'=>'0']);
            $this->now=1000.351;$service->tick(false);self::assertFalse($service->getCall($id)['videoSendHeld']);
            self::assertSame('peer-ready',$this->events['voip_video_send_released'][0]['reason']);
        } finally { $service->close(); }
    }

    public function testEarlySignalsCannotResurrectAnEndedCall():void
    {
        $service=$this->service();$call=$service->offer('222@lid',true);$id=$call['callId'];
        $this->receive($service,$call,'mute_v2',attrs:['mute-state'=>'0']);$service->terminate($id);
        $this->receive($service,$call,'accept');$this->now+=3;$service->tick(false);
        self::assertSame('ended',$service->getCall($id)['state']);self::assertArrayNotHasKey('voip_video_send_released',$this->events);
        $service->close();
    }

    public function testUnreadableMuteStillSignalsReadinessWithoutInventingMicrophoneState():void
    {
        $service=$this->service();$call=$service->offer('222@lid',true);
        try {
            $this->receive($service,$call,'mute_v2',attrs:['mute-state'=>'unknown']);
            $this->receive($service,$call,'accept');$this->now+=0.151;$service->tick(false);
            self::assertFalse($service->getCall($call['callId'])['videoSendHeld']);
            self::assertArrayNotHasKey('peerAudioMuted',$service->getCall($call['callId']));
            self::assertSame('peer-ready',$this->events['voip_video_send_released'][0]['reason']);
        } finally { $service->close(); }
    }
}
