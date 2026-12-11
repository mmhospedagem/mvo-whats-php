<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Protocol\{BinaryNode,StatusStanza};
use PHPUnit\Framework\TestCase;

final class StatusStanzaTest extends TestCase
{
    public function testStatusAckPreservesLiteralIdentifiersAndUsesNewsletterRules():void
    {
        foreach(['status@broadcast','100-200@g.us','123@newsletter']as$from){
            $node=new BinaryNode('status',['id'=>'0','from'=>$from,'type'=>'media','participant'=>'200:7@lid','recipient'=>'100@lid']);
            $ack=StatusStanza::ack($node);self::assertSame('ack',$ack->tag);
            $expected=['class'=>'status','id'=>'0','to'=>$from,'type'=>'media'];
            if($from!=='123@newsletter')$expected['participant']='200:7@lid';
            self::assertSame($expected,$ack->attrs);
        }
    }
    public function testTypelessStatusNacksAndMissingIdentifiersNeverInventAnAddress():void
    {
        foreach(['status@broadcast'=>'490','100-200@g.us'=>'490','123@newsletter'=>'500']as$from=>$error){
            $ack=StatusStanza::ack(new BinaryNode('status',['id'=>'S','from'=>$from,'participant'=>'200:7@lid']));
            self::assertSame(['class'=>'status','id'=>'S','to'=>$from,'participant'=>'200:7@lid','error'=>$error],$ack->attrs);
        }
        foreach([[],['id'=>'S'],['from'=>'status@broadcast'],['id'=>'','from'=>'status@broadcast'],['id'=>'S','from'=>'']]as$attrs)
            self::assertNull(StatusStanza::ack(new BinaryNode('status',$attrs)));
        self::assertNull(StatusStanza::ack(new BinaryNode('message',['id'=>'M','from'=>'status@broadcast'])));
    }
    public function testDeliveryStatusContextIsIndependentOfAckClass():void
    {
        self::assertFalse(StatusStanza::isContext(new BinaryNode('message',['from'=>'100-200@g.us'],[new BinaryNode('meta',['other'=>'true'])])));
        foreach([
            ['message','status@broadcast',null,true],['status','100-200@g.us',null,true],
            ['message','100-200@g.us','true',true],['message','100-200@g.us','false',false],
            ['message','100-200@g.us','1',false],['message','100-200@g.us',null,false],
            ['status','200@lid',null,false],['message','200@lid','true',false],
        ]as[$tag,$from,$meta,$expected]){
            $node=new BinaryNode($tag,['id'=>'S','from'=>$from],$meta===null?null:[new BinaryNode('meta',['is_group_status'=>$meta])]);
            self::assertSame($expected,StatusStanza::isContext($node));
            self::assertSame($tag==='status',StatusStanza::ack($node)!==null);
        }
    }
}
