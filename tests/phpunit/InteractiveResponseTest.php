<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Message\{ContentBuilder,ContentDecoder,InteractiveResponse,MessageCodec};
use MVO\Protocol\SchemaCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InteractiveResponseTest extends TestCase
{
    public static function replies():iterable
    {
        yield 'buttons'=>['buttonsResponseMessage',['selectedButtonId'=>'0','selectedDisplayText'=>'Ajuda ✅'],'buttons'];
        yield 'list'=>['listResponseMessage',['singleSelectReply'=>['selectedRowId'=>'0'],'title'=>'Ajuda ✅','description'=>'Opção escolhida'],'list'];
        yield 'template and carousel'=>['templateButtonReplyMessage',['selectedId'=>'0','selectedDisplayText'=>'Ajuda ✅','selectedIndex'=>0,'selectedCarouselCardIndex'=>0],'template'];
        yield 'native'=>['interactiveResponseMessage',['body'=>['text'=>'Ajuda ✅'],'nativeFlowResponseMessage'=>['name'=>'single_select','version'=>0,'paramsJson'=>'{"id":"0","empty":{},"big":9223372036854775808}']],'native_flow'];
    }
    #[DataProvider('replies')]
    public function testRepliesHaveTheSameChoiceAndQuoteFieldsAcrossWrappers(string $field,array $body,string $type):void
    {
        $body['contextInfo']=['stanzaId'=>'ORIGINAL','participant'=>'123:7@lid','remoteJid'=>'123@g.us'];
        $proto=[$field=>$body];$before=$proto;
        foreach([$proto,['ephemeralMessage'=>['message'=>['deviceSentMessage'=>['destinationJid'=>'123@g.us','message'=>$proto]]]],['key'=>['id'=>'REPLY'],'message'=>$proto]] as $input){
            $reply=InteractiveResponse::parse($input);self::assertSame($type,$reply['type']);self::assertSame('0',$reply['id']);self::assertSame('Ajuda ✅',$reply['text']);
            self::assertSame('ORIGINAL',$reply['quotedId']);self::assertSame('123:7@lid',$reply['quotedParticipant']);self::assertSame('123@g.us',$reply['quotedRemoteJid']);
            if($type==='template'){self::assertSame(0,$reply['index']);self::assertSame(0,$reply['carouselCardIndex']);}
            if($type==='native_flow'){self::assertInstanceOf(\stdClass::class,$reply['params']->empty);self::assertSame('9223372036854775808',$reply['params']->big);self::assertSame(0,$reply['version']);}
        }
        $decoded=MessageCodec::decode(SchemaCodec::encode('Message',$proto));self::assertEquals(InteractiveResponse::parse($proto),$decoded['interactiveResponse']);self::assertSame($before,$proto);
    }
    public function testBrokenHugeAndNonObjectParamsRemainReadableWithoutInventingIds():void
    {
        foreach(['{','null','[1,2]','true',str_repeat('x',262145),'"scalar"','{"id":123}'] as $json){
            $proto=['interactiveResponseMessage'=>['body'=>['text'=>'Texto original'],'nativeFlowResponseMessage'=>['name'=>'flow','paramsJson'=>$json]]];
            $reply=ContentDecoder::interactiveResponse($proto);self::assertSame($json,$reply['paramsJson']);self::assertNull($reply['id']);self::assertSame('Texto original',$reply['text']);
        }
        self::assertNull(InteractiveResponse::parse(['conversation'=>'hello']));self::assertNull(InteractiveResponse::parse(['viewOnceMessage'=>[]]));
    }
    public function testNativeFlowNameIsAddedOnlyToARealNamedResponseAndSurvivesWrappers():void
    {
        $proto=['interactiveResponseMessage'=>['nativeFlowResponseMessage'=>['name'=>'galaxy_message','paramsJson'=>'{}','version'=>3]]];
        foreach([$proto,['ephemeralMessage'=>['message'=>$proto]]] as $message){
            $built=ContentBuilder::build(['type'=>'raw','message'=>$message],'123@lid');
            self::assertSame('native_flow_response',$built['encAttrs']['mediatype']);self::assertSame('galaxy_message',$built['encAttrs']['native_flow_name']);
        }
        $proto['interactiveResponseMessage']['nativeFlowResponseMessage']['name']='';
        self::assertArrayNotHasKey('native_flow_name',ContentBuilder::build(['type'=>'raw','message'=>$proto],'123@lid')['encAttrs']);
    }
    public function testListEnumsAndDefaultProduceTheCorrectCompanionWithoutChangingThePayload():void
    {
        foreach([1=>'single_select',2=>'product_list','SINGLE_SELECT'=>'single_select','PRODUCT_LIST'=>'product_list',0=>'single_select'] as $listType=>$expected){
            $message=['listMessage'=>['listType'=>$listType]];$built=ContentBuilder::build(['type'=>'raw','message'=>$message],'123@lid',['listCompanionMode'=>'by-type']);
            self::assertSame($expected,$built['companionNodes'][0]->child('list')->attrs['type']);self::assertSame($message,$built['proto']);
        }
    }
    public function testHistoryRebuildsObjectParametersWithoutPersistingTheProjection():void
    {
        $store=new \MVO\Signal\SignalStore(':memory:');$history=new \MVO\History\HistoryStore($store);
        $proto=['interactiveResponseMessage'=>['nativeFlowResponseMessage'=>['name'=>'quick_reply','paramsJson'=>'{"id":"0","empty":{}}','version'=>1]]];
        try {
            $history->recordWebMessage(['key'=>['id'=>'CLICK','remoteJid'=>'123@lid','fromMe'=>false],'message'=>$proto],'123@lid');
            foreach([1,2] as $_){$reply=$history->getMessage('123@lid','CLICK')['interactiveResponse'];self::assertSame('0',$reply['id']);self::assertInstanceOf(\stdClass::class,$reply['params']->empty);}
            $raw=$history->getStoredMessage('123@lid','CLICK');self::assertSame($proto,$raw['proto']);self::assertArrayNotHasKey('interactiveResponse',$raw);
        } finally { $store->close(); }
    }
}
