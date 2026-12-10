<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Protocol\{BinaryData,BinaryNode};
use MVO\Service\AbPropsService;
use MVO\Signal\SignalStore;
use PHPUnit\Framework\TestCase;

final class AbPropsCacheTest extends TestCase
{
    private function reply(bool $enabled):BinaryNode
    {
        $props=[];
        foreach(['pq_keys_upload','pq_1on1_message_enabled']as $name)$props[]=new BinaryNode('prop',['config_code'=>(string)AbPropsService::catalogue()[$name]['code'],'config_value'=>$enabled?'true':'false']);
        return new BinaryNode('iq',['type'=>'result'],[new BinaryNode('props',['hash'=>'FRESH','refresh_id'=>'12'], $props)]);
    }
    public function testLegacyCacheRequestsFullPropsAndLearnsNewServerFlags():void
    {
        $store=new SignalStore(':memory:');
        try{
            $store->set('abprops','state',BinaryData::encode(['values'=>['tctoken_duration'=>123],'hash'=>'OLD','refreshId'=>8]));
            $service=new AbPropsService(function(BinaryNode $node):BinaryNode{self::assertSame(['protocol'=>'1'],$node->child('props')->attrs);return $this->reply(true);},$store);
            self::assertSame(123,$service->getConfigValue('tctoken_duration'));self::assertFalse($service->getConfigValue('pq_keys_upload'));
            $service->sync();self::assertTrue($service->getConfigValue('pq_keys_upload'));self::assertTrue($service->getConfigValue('pq_1on1_message_enabled'));
            $state=BinaryData::decode($store->get('abprops','state'));self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$state['catalogueHash']);
            $restored=new AbPropsService(function(BinaryNode $node):BinaryNode{self::assertSame(['protocol'=>'1','hash'=>'FRESH','refresh_id'=>'12'],$node->child('props')->attrs);return $this->reply(true);},$store);
            $restored->sync();self::assertTrue($restored->getConfigValue('pq_keys_upload'));
        }finally{$store->close();}
    }
    public function testChangedCatalogueRefreshDoesNotForceEnableServerFlags():void
    {
        $store=new SignalStore(':memory:');
        try{
            $store->set('abprops','state',BinaryData::encode(['values'=>['pq_keys_upload'=>false],'hash'=>'OLD','refreshId'=>8,'catalogueHash'=>str_repeat('0',64)]));
            $service=new AbPropsService(function(BinaryNode $node):BinaryNode{self::assertSame(['protocol'=>'1'],$node->child('props')->attrs);return $this->reply(false);},$store);
            $service->sync();self::assertFalse($service->getConfigValue('pq_keys_upload'));self::assertFalse($service->getConfigValue('pq_1on1_message_enabled'));
        }finally{$store->close();}
    }
    public function testFailedRefreshPreservesDurableStateAndStillRequiresFullQuery():void
    {
        $store=new SignalStore(':memory:');
        try{
            $old=BinaryData::encode(['values'=>['tctoken_duration'=>123],'hash'=>'OLD','refreshId'=>8]);$store->set('abprops','state',$old);$calls=0;
            $service=new AbPropsService(static function(BinaryNode $node)use(&$calls):BinaryNode{$calls++;self::assertSame(['protocol'=>'1'],$node->child('props')->attrs);throw new \RuntimeException('offline fixture');},$store);
            try{$service->sync();self::fail('Expected failed refresh');}catch(\RuntimeException $e){self::assertSame('offline fixture',$e->getMessage());}
            self::assertSame(3,$calls);self::assertSame($old,$store->get('abprops','state'));self::assertSame(123,$service->getConfigValue('tctoken_duration'));
            $restored=new AbPropsService(function(BinaryNode $node):BinaryNode{self::assertSame(['protocol'=>'1'],$node->child('props')->attrs);return $this->reply(false);},$store);$restored->sync();self::assertFalse($restored->getConfigValue('pq_keys_upload'));
        }finally{$store->close();}
    }
}
