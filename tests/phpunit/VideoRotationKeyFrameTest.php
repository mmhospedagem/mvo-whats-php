<?php
declare(strict_types=1);
namespace MVO\Tests;
use MVO\Voip\{CallMediaEngine,OpusCodec,Rtcp,Rtp};
use PHPUnit\Framework\TestCase;
final class VideoRotationKeyFrameTest extends TestCase
{
    private ?CallMediaEngine $engine=null;
    protected function tearDown():void{$this->engine?->close();}
    private function engine(float &$now,array &$frames,array &$controls,?\Closure $send=null):CallMediaEngine
    {
        if(!extension_loaded('FFI')||!is_file(OpusCodec::defaultLibrary()))self::markTestSkipped('Optional Opus unavailable');
        return $this->engine=new CallMediaEngine(new OpusCodec(),static fn($payload,$timestamp,$pt,$slot,$marker)=>Rtp::encode($payload,55,1,$timestamp,$pt,$marker),static function(){},$send??static function(string $packet)use(&$controls):void{$controls[]=$packet;},['now'=>static function()use(&$now):float{return $now;},'emit'=>static function(string $event,array $frame)use(&$frames):void{if($event==='voip_video_frame')$frames[]=$frame;}]);
    }
    private function packet(int $ssrc,int $sequence,int $timestamp,?int $rotation=null,bool $marker=true,bool $key=true,int $profile=0xdebe):array{return ['kind'=>'rtp',...Rtp::decode(Rtp::encode($key?"\x65\x01":"\x41\x01",$ssrc,$sequence,$timestamp,97,$marker,[], $rotation===null?null:"\x30".chr($rotation)."\0\0",$profile))];}
    public function testRotationUnderBothProfilesAndMalformedElements():void
    {
        foreach([0xdebe,0xbede]as$profile)foreach(range(0,3)as$r)self::assertSame($r,Rtp::videoRotation($profile,"\x10\x08\x30".chr(0x20|$r)));
        foreach(["\x01\0\x30\x01","\xf0\0\x30\x02","\x33\x03"]as$bad)self::assertNull(Rtp::videoRotation(0xdebe,$bad));
        self::assertNull(Rtp::videoRotation(0x1234,"\x30\x01"));
    }
    public function testRotationIsStickyPerStreamAndBelongsToTheFlushedFrame():void
    {
        $now=1000.0;$frames=[];$controls=[];$e=$this->engine($now,$frames,$controls);
        $e->handlePacket($this->packet(11,1,90,1,false));$e->handlePacket($this->packet(11,2,180,2));
        self::assertSame([1,2],array_column($frames,'rotation'));$e->handlePacket($this->packet(11,3,270));self::assertSame(2,$frames[2]['rotation']);
        $e->handlePacket($this->packet(22,1,90));self::assertNull($frames[3]['rotation']);$e->handlePacket($this->packet(22,2,180,0,true,true,0xbede));self::assertSame(0,$frames[4]['rotation']);
    }
    public function testRequestTargetsAllOrOneStreamAndSharesPacingWithAutomaticRequests():void
    {
        $now=1000.0;$frames=[];$controls=[];$e=$this->engine($now,$frames,$controls);self::assertFalse($e->requestVideoKeyFrame());
        $e->handlePacket($this->packet(0,1,90));$e->handlePacket($this->packet(22,1,90));self::assertFalse($e->requestVideoKeyFrame(999));self::assertTrue($e->requestVideoKeyFrame(0));
        self::assertSame(0,Rtcp::parse($controls[0])[0]['mediaSsrc']);self::assertSame('fir',Rtcp::parse($controls[1])[0]['kind']);self::assertTrue($e->requestVideoKeyFrame(22));self::assertCount(4,$controls);
        $now=1499;self::assertFalse($e->requestVideoKeyFrame());$now=1500;self::assertTrue($e->requestVideoKeyFrame());self::assertCount(8,$controls);
        $now=2000;$e->handlePacket($this->packet(33,1,90,null,true,false));self::assertCount(10,$controls);$now=2499;self::assertFalse($e->requestVideoKeyFrame(33));$now=2500;self::assertTrue($e->requestVideoKeyFrame(33));
    }
    public function testFailedFeedbackDoesNotPaceANewAttemptAndOneThrowingStreamDoesNotBlockOthers():void
    {
        $now=1000.0;$frames=[];$controls=[];$up=false;$bad=11;
        $send=static function(string $packet)use(&$up,&$bad,&$controls):bool{if(!$up)return false;$p=Rtcp::parse($packet)[0];if(($p['mediaSsrc']??null)===$bad)throw new \RuntimeException('test unavailable stream');$controls[]=$packet;return true;};
        $e=$this->engine($now,$frames,$controls,$send);$e->handlePacket($this->packet(11,1,90));$e->handlePacket($this->packet(22,1,90));self::assertFalse($e->requestVideoKeyFrame());$up=true;self::assertTrue($e->requestVideoKeyFrame());self::assertCount(2,$controls);$bad=-1;self::assertTrue($e->requestVideoKeyFrame(11));self::assertCount(4,$controls);
    }
}
