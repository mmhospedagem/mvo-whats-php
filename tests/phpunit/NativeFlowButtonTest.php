<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Message\{ButtonsBuilder,NativeFlowButton};
use MVO\Protocol\SchemaCodec;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NativeFlowButtonTest extends TestCase
{
    public static function buttons():iterable
    {
        yield 'reply'=>[['type'=>'quick_reply','text'=>'Sim ✅','id'=>'0'],'quick_reply',['display_text'=>'Sim ✅','id'=>'0']];
        yield 'copy'=>[['type'=>'cta_copy','text'=>'Copiar','code'=>'001234'],'cta_copy',['display_text'=>'Copiar','copy_code'=>'001234']];
        yield 'url'=>[['type'=>'cta_url','text'=>'Abrir','url'=>'https://example.com/a','merchantUrl'=>'https://example.com'],'cta_url',['display_text'=>'Abrir','url'=>'https://example.com/a','merchant_url'=>'https://example.com']];
        yield 'call'=>[['type'=>'cta_call','text'=>'Ligar','phoneNumber'=>'+5511999999999'],'cta_call',['display_text'=>'Ligar','phone_number'=>'+5511999999999']];
        yield 'location'=>[['type'=>'send_location'],'send_location',[]];
        yield 'select'=>[['type'=>'single_select','title'=>'Escolher','sections'=>[['title'=>'Equipe','highlightLabel'=>'Novo','rows'=>[['id'=>'0','title'=>'Ajuda','description'=>'Suporte']]]]],'single_select',['title'=>'Escolher','sections'=>[['title'=>'Equipe','highlight_label'=>'Novo','rows'=>[['id'=>'0','title'=>'Ajuda','description'=>'Suporte']]]]]];
    }
    #[DataProvider('buttons')]
    public function testStructuredButtonsEncodeExpectedParametersWithoutForcingVersion(array $button,string $name,array $params):void
    {
        $before=$button;$message=ButtonsBuilder::build(['contentText'=>'Menu','buttons'=>[$button]]);$flow=$message['interactiveMessage']['nativeFlowMessage'];
        self::assertSame($name,$flow['buttons'][0]['name']);self::assertSame($params,json_decode($flow['buttons'][0]['buttonParamsJson'],true,32,JSON_THROW_ON_ERROR));
        if($name==='send_location')self::assertSame('{}',$flow['buttons'][0]['buttonParamsJson']);
        self::assertArrayNotHasKey('messageVersion',$flow);self::assertArrayNotHasKey('messageParamsJson',$flow);
        self::assertEquals($message,SchemaCodec::decode('Message',SchemaCodec::encode('Message',$message)));self::assertSame($before,$button);
    }
    public function testGroupingDiagnosticsAreAdvisoryAndContainNoButtonSecrets():void
    {
        $quick=['type'=>'quick_reply','text'=>'Reply','id'=>'0'];$copy=['type'=>'cta_copy','text'=>'Copy','code'=>'PRIVATE-CODE'];
        $mixed=['buttons'=>[$quick,$copy]];self::assertSame('mixed_button_groups',ButtonsBuilder::diagnostics($mixed)[0]['code']);self::assertNotEmpty(ButtonsBuilder::build($mixed));
        self::assertStringNotContainsString('PRIVATE-CODE',json_encode(ButtonsBuilder::diagnostics($mixed)));
        self::assertSame([],ButtonsBuilder::diagnostics(['buttons'=>array_fill(0,3,$copy)]));
        self::assertSame(3,ButtonsBuilder::diagnostics(['buttons'=>array_fill(0,4,$copy)])[0]['limit']);
        $buttons=[];for($i=0;$i<11;$i++)$buttons[]=[...$quick,'id'=>(string)$i];
        self::assertSame(10,ButtonsBuilder::diagnostics(['buttons'=>$buttons])[0]['limit']);array_pop($buttons);self::assertSame([],ButtonsBuilder::diagnostics(['buttons'=>$buttons]));
    }
    public function testRawButtonObjectAndJsonEscapeHatchesPreserveUnknownFlows():void
    {
        $json='{ "future": {}, "id": "001" }';self::assertSame($json,NativeFlowButton::build(['name'=>'future_flow','buttonParamsJson'=>$json])['buttonParamsJson']);
        self::assertSame('{"future":true}',NativeFlowButton::build(['name'=>'future_flow','params'=>['future'=>true]])['buttonParamsJson']);
        $this->expectException(\InvalidArgumentException::class);ButtonsBuilder::build(['buttons'=>[['type'=>'quick_reply','text'=>'A','id'=>'0'],['buttonId'=>'0','buttonText'=>['displayText'=>'B']]]]);
    }
    public static function invalidButtons():iterable
    {
        yield [['type'=>'cta_url','text'=>'Open','url'=>'javascript:alert(1)']];
        yield [['type'=>'cta_url','text'=>'Open','url'=>'https://user:pass@example.com']];
        yield [['type'=>'cta_call','text'=>'Call','phoneNumber'=>'invalid']];
        yield [['type'=>'cta_copy','text'=>'Copy','code'=>'']];
        yield [['type'=>'quick_reply','text'=>"\xff",'id'=>'a']];
        yield [['type'=>'single_select','title'=>'Select','sections'=>[]]];
        yield [['type'=>'single_select','title'=>'Select','sections'=>[['rows'=>[['id'=>'x','title'=>'A'],['id'=>'x','title'=>'B']]]]]];
        yield [['name'=>'raw','params'=>['x'=>1],'buttonParamsJson'=>'{}']];
        yield [['name'=>'raw','buttonParamsJson'=>'[]']];
        yield [['type'=>'cta_copy','text'=>'Copy','code'=>'x','unexpected'=>true]];
    }
    #[DataProvider('invalidButtons')]
    public function testMalformedStructuredButtonsAreRejectedBeforeEncoding(array $button):void
    {
        $this->expectException(\InvalidArgumentException::class);NativeFlowButton::build($button);
    }
}
