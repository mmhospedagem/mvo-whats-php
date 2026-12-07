<?php
declare(strict_types=1);
namespace MVO\Tests;

use MVO\Protocol\BinaryNode;
use MVO\Service\{AccountLimitsService,ServiceException,Services};
use MVO\Transport\SessionRestartRequired;
use PHPUnit\Framework\TestCase;

final class AccountLimitsTest extends TestCase
{
    public function testQueriesUseExpectedReadOnlyOperationsAndZeroQuotaDoesNotGrantPermission():void
    {
        $requests=[];$services=new Services(static function(BinaryNode $node)use(&$requests):BinaryNode{
            $requests[]=$node;$id=$node->child('query')->attrs['query_id'];
            $data=$id==='24503548349331633'?['xwa2_message_capping_info'=>['total_quota'=>0,'used_quota'=>0,'capping_status'=>'NONE','ote_status'=>'NOT_ELIGIBLE','mv_status'=>'NOT_ELIGIBLE','cycle_start_timestamp'=>'1796300000','cycle_end_timestamp'=>'1796386400','server_sent_timestamp'=>'1796300060']]:['xwa2_fetch_account_reachout_timelock'=>['is_active'=>false,'enforcement_type'=>null,'time_enforcement_ends'=>null]];
            return self::response($data);
        },static function():never{throw new \LogicException('Diagnostics must not send');},static fn():array=>[]);
        $out=$services->accountLimits()->query();self::assertSame('available',$out['availability']);self::assertSame(0,$out['newChat']['totalQuota']);self::assertFalse($out['reachout']['isActive']);self::assertFalse($out['sendPermissionInferred']);self::assertSame([],$out['errors']);self::assertCount(2,$requests);
        foreach($requests as$node){self::assertSame('get',$node->attrs['type']);self::assertSame('w:mex',$node->attrs['xmlns']);}
        $body=json_decode($requests[0]->child('query')->content,true,512,JSON_THROW_ON_ERROR);self::assertSame(['input'=>['type'=>'INDIVIDUAL_NEW_CHAT_MSG']],$body['variables']);
    }
    public function testIndependentUnavailableQueryRetainsOtherObservationAndRedactsFailure():void
    {
        $calls=0;$services=new Services(static function()use(&$calls):BinaryNode{
            if(++$calls===1)throw new ServiceException('mex','403','PRIVATE_TOKEN_AND_REASON');
            return self::response(['xwa2_fetch_account_reachout_timelock'=>['is_active'=>true,'time_enforcement_ends'=>'1796386400','enforcement_type'=>'BIZ_QUALITY']]);
        },static function():void{},static fn():array=>[]);
        $out=$services->accountLimits()->query();self::assertSame('partial',$out['availability']);self::assertNull($out['newChat']);self::assertTrue($out['reachout']['isActive']);self::assertSame('403',$out['errors'][0]['serverCode']);self::assertStringNotContainsString('PRIVATE',json_encode($out));
    }
    public function testAbsentOrInvalidResponsesNeverBecomeUnlimitedOrUnrestricted():void
    {
        $services=new Services(static fn():BinaryNode=>self::response(['xwa2_message_capping_info'=>['total_quota'=>-1,'used_quota'=>0],'xwa2_fetch_account_reachout_timelock'=>['is_active'=>'false']]),static function():void{},static fn():array=>[]);
        $out=$services->accountLimits()->query();self::assertSame('unavailable',$out['availability']);self::assertNull($out['newChat']);self::assertNull($out['reachout']);self::assertCount(2,$out['errors']);self::assertFalse($out['sendPermissionInferred']);
    }
    public function testConnectionGenerationChangeInterruptsTheDiagnostic():void
    {
        $services=new Services(static function():never{throw new SessionRestartRequired('Reconnect');},static function():void{},static fn():array=>[]);
        $this->expectException(SessionRestartRequired::class);$services->accountLimits()->query();
    }
    private static function response(array $data):BinaryNode{return new BinaryNode('iq',['type'=>'result'],[new BinaryNode('result',['format'=>'json'],json_encode(['data'=>$data],JSON_THROW_ON_ERROR))]);}
}
