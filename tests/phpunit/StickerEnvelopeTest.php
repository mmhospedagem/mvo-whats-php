<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Media\MediaTransfer;
use MVO\Message\{ContentBuilder,ContentDecoder};
use MVO\Protocol\SchemaCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Regression cases from Zapo d0590fc, using the PHP schema and copy semantics. */
final class StickerEnvelopeTest extends TestCase
{
    private const TO='5511999999999@s.whatsapp.net';
    public static function envelopes():iterable
    {
        foreach(['ephemeralMessage','viewOnceMessage','viewOnceMessageV2','viewOnceMessageV2Extension',
            'documentWithCaptionMessage','groupMentionedMessage','deviceSentMessage','botInvokeMessage',
            'groupStatusMessage','groupStatusMessageV2','botForwardedMessage','lottieStickerMessage',
            'audioStickerMessage','spoilerMessage']as$name)yield $name=>[$name];
    }
    private static function sticker():array
    {
        return ['stickerMessage'=>['directPath'=>'/fixture/sticker','mediaKey'=>str_repeat('k',32),
            'mimetype'=>'image/webp','isLottie'=>true,'audioMessage'=>['mimetype'=>'audio/ogg'],
            'contextInfo'=>['mentionedJid'=>['123456789@lid']]]];
    }
    #[DataProvider('envelopes')]
    public function testQuoteAndTimersReachTheInnerStickerWithoutMutatingReferencedInput(string $name):void
    {
        $sticker=self::sticker();$wrapper=['message'=>&$sticker];
        if($name==='deviceSentMessage')$wrapper['destinationJid']=self::TO;
        $message=['messageContextInfo'=>['paddingBytes'=>'keep'],'deviceSentMessage'=>['destinationJid'=>self::TO,'message'=>[$name=>&$wrapper]]];
        $before=serialize($message);
        $built=ContentBuilder::build(['type'=>'raw','message'=>$message,
            'quote'=>['id'=>'QUOTED','remoteJid'=>self::TO,'fromMe'=>false],
            'contextInfo'=>['expirationSeconds'=>86400,'ephemeralSettingTimestamp'=>1700000000]],self::TO);
        self::assertSame($before,serialize($message),'Context application must not modify caller-owned references');
        self::assertSame('media',$built['attrs']['type']);self::assertSame('sticker',$built['encAttrs']['mediatype']);
        $decoded=ContentDecoder::decode($built['bytes']);
        self::assertSame('audio-sticker',$decoded['kind']);self::assertSame('QUOTED',$decoded['quote']['id']);
        self::assertSame(86400,$decoded['context']['expiration']);self::assertSame(1700000000,$decoded['context']['ephemeralSettingTimestamp']);
        self::assertSame(['123456789@lid'],$decoded['context']['mentionedJid']);
        self::assertSame('keep',$decoded['messageContextInfo']['paddingBytes']);
        self::assertArrayNotHasKey('contextInfo',$built['proto']['deviceSentMessage']['message'][$name]);
        self::assertSame(self::TO,ContentDecoder::unwrap($built['proto'])['destination']);
        $payload=MediaTransfer::resolvePayload($built['proto']);
        self::assertSame('sticker',$payload['mediaType']);self::assertSame('/fixture/sticker',$payload['directPath']);
        self::assertTrue($decoded['data']['isLottie']);self::assertSame('audio/ogg',$decoded['data']['audioMessage']['mimetype']);
    }
    public static function emptyStickerEnvelopes():iterable
    {
        foreach(['lottieStickerMessage','audioStickerMessage']as$name){
            yield $name.' omitted'=>[[$name=>[]]];
            yield $name.' null'=>[[$name=>['message'=>null]]];
        }
    }
    #[DataProvider('emptyStickerEnvelopes')]
    public function testEmptyStickerEnvelopesRetainTheStickerTransportType(array $message):void
    {
        self::assertSame($message,ContentDecoder::unwrap($message)['message']);
        $built=ContentBuilder::build(['type'=>'raw','message'=>$message],self::TO);
        self::assertSame('media',$built['attrs']['type']);self::assertSame('sticker',$built['encAttrs']['mediatype']);
        self::assertSame('sticker',ContentDecoder::decode($built['bytes'])['kind']);
        self::assertNull(MediaTransfer::resolvePayload($message));
    }
    public function testAnInvalidStickerBodyStillFailsValidation():void
    {
        $this->expectException(\UnexpectedValueException::class);
        ContentDecoder::unwrap(['audioStickerMessage'=>['message'=>'invalid']]);
    }
    public function testPlainContentAndItsReferencedContextAreNeverChanged():void
    {
        $expiration=0;$quoted='ORIGINAL';$context=['expiration'=>&$expiration,'stanzaId'=>&$quoted];
        $body=['text'=>'Fixture','contextInfo'=>&$context];$message=['extendedTextMessage'=>&$body];
        $before=serialize($message);
        $built=ContentBuilder::build(['type'=>'raw','message'=>$message,
            'contextInfo'=>['quotedMessageId'=>'NEW','expirationSeconds'=>60]],self::TO);
        self::assertSame($before,serialize($message));self::assertSame(0,$expiration);self::assertSame('ORIGINAL',$quoted);
        self::assertSame('NEW',$built['proto']['extendedTextMessage']['contextInfo']['stanzaId']);
        self::assertSame(60,$built['proto']['extendedTextMessage']['contextInfo']['expiration']);
    }
    public function testOtherMissingEnvelopeBodiesStillFailValidation():void
    {
        $this->expectException(\UnexpectedValueException::class);
        ContentDecoder::unwrap(['ephemeralMessage'=>[]]);
    }
    public function testStickerEnvelopeNestingStillHasABound():void
    {
        $message=self::sticker();for($i=0;$i<10;++$i)$message=['audioStickerMessage'=>['message'=>$message]];
        $this->expectException(\LengthException::class);ContentDecoder::unwrap($message);
    }
    public function testAContextFreeRawStickerKeepsItsExactEnvelopeOnTheWire():void
    {
        $message=['lottieStickerMessage'=>['message'=>self::sticker()]];
        $before=serialize($message);$built=ContentBuilder::build(['type'=>'raw','message'=>$message],self::TO);
        self::assertSame(SchemaCodec::encode('Message',$message),$built['bytes']);self::assertSame($before,serialize($message));
    }
}
