<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Message\{ContentBuilder,InteractiveStanza};
use MVO\Protocol\SchemaCodec;
use PHPUnit\Framework\TestCase;

/** Live evidence: legacy listType=1/product_list delivered; single_select companion rejected 405. */
final class ListCompatibilityTest extends TestCase
{
    public function testFiveOptionMenuPreservesThePreviouslyDeliveredEnvelopeByDefault():void
    {
        $rows=[];for($i=1;$i<=5;++$i)$rows[]=['rowId'=>'option_'.$i,'title'=>'Option '.$i,'description'=>''];
        $message=['listMessage'=>['title'=>'Menu','description'=>'Choose an option','buttonText'=>'Open','footerText'=>'Support','listType'=>'SINGLE_SELECT','sections'=>[['title'=>'Options','rows'=>$rows]]]];
        foreach([$message,['ephemeralMessage'=>['message'=>$message]]]as$proto){
            $built=ContentBuilder::build(['type'=>'raw','message'=>$proto],'123@lid');
            self::assertSame($proto,$built['proto']);self::assertSame('media',$built['attrs']['type']);self::assertSame('list',$built['encAttrs']['mediatype']);
            self::assertSame(['type'=>'product_list','v'=>'2'],$built['companionNodes'][0]->child('list')->attrs);
            $decoded=SchemaCodec::decode('Message',$built['bytes']);$inner=isset($decoded['ephemeralMessage'])?$decoded['ephemeralMessage']['message']:$decoded;
            self::assertSame(1,$inner['listMessage']['listType']);self::assertEquals($rows,$inner['listMessage']['sections'][0]['rows']);
        }
    }
    public function testProtocolTypeMappingIsExplicitAndProductListsStayProductLists():void
    {
        self::assertSame('single_select',InteractiveStanza::build(['listMessage'=>['listType'=>1]],123,false,'by-type')['nodes'][0]->child('list')->attrs['type']);
        foreach(['compatibility','by-type']as$mode)self::assertSame('product_list',InteractiveStanza::build(['listMessage'=>['listType'=>2]],123,false,$mode)['nodes'][0]->child('list')->attrs['type']);
    }
    public function testInvalidModeFailsBeforeAnyStanzaCanBeSubmitted():void
    {
        foreach([[],1,'unknown',true]as$mode){
            try{ContentBuilder::build(['type'=>'raw','message'=>['listMessage'=>['listType'=>1]]],'123@lid',['listCompanionMode'=>$mode]);self::fail('Invalid mode was accepted');}
            catch(\InvalidArgumentException $error){self::assertSame('Invalid list companion mode',$error->getMessage());}
        }
    }
}
