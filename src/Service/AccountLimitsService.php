<?php
declare(strict_types=1);
namespace MVO\Service;

/** Read-only observations of account messaging restrictions. No send permission is inferred. */
final class AccountLimitsService
{
    public function __construct(private readonly MexService $mex){}
    /** @return array<string,mixed> */
    public function query():array
    {
        $errors=[];$capping=null;$reachout=null;
        foreach(['FetchNewChatMessageCappingInfo','FetchReachoutTimelock']as$operation){
            try{
                $data=$this->mex->run($operation,$operation==='FetchNewChatMessageCappingInfo'?['input'=>['type'=>'INDIVIDUAL_NEW_CHAT_MSG']]:[]);
                if($operation==='FetchNewChatMessageCappingInfo'){
                    $row=$data['xwa2_message_capping_info']??null;
                    if(!is_array($row)||!is_int($row['total_quota']??null)||$row['total_quota']<0||!is_int($row['used_quota']??null)||$row['used_quota']<0)throw new \UnexpectedValueException('Capping info unavailable');
                    $capping=['totalQuota'=>$row['total_quota'],'usedQuota'=>$row['used_quota'],'cappingStatus'=>self::text($row['capping_status']??null),'oteStatus'=>self::text($row['ote_status']??null),'mvStatus'=>self::text($row['mv_status']??null),
                        'cycleStartTimestamp'=>self::timestamp($row['cycle_start_timestamp']??null),'cycleEndTimestamp'=>self::timestamp($row['cycle_end_timestamp']??null),'serverSentTimestamp'=>self::timestamp($row['server_sent_timestamp']??null)];
                }else{
                    $row=$data['xwa2_fetch_account_reachout_timelock']??null;
                    if(!is_array($row)||!is_bool($row['is_active']??null))throw new \UnexpectedValueException('Reachout info unavailable');
                    $reachout=['isActive'=>$row['is_active'],'timeEnforcementEnds'=>self::timestamp($row['time_enforcement_ends']??null),'enforcementType'=>self::text($row['enforcement_type']??null)];
                }
            }catch(ServiceException $error){$errors[]=['operation'=>$operation,'reason'=>'server_rejected','serverCode'=>$error->serverCode];}
            catch(\UnexpectedValueException|\JsonException){$errors[]=['operation'=>$operation,'reason'=>'unavailable_or_invalid_response','serverCode'=>null];}
        }
        return ['source'=>'whatsapp','queriedAt'=>time(),'availability'=>$capping!==null&&$reachout!==null?'available':($capping!==null||$reachout!==null?'partial':'unavailable'),
            'newChat'=>$capping,'reachout'=>$reachout,'sendPermissionInferred'=>false,'errors'=>$errors];
    }
    private static function text(mixed $value):?string{return is_string($value)&&strlen($value)<=128&&preg_match('/^[A-Z0-9_]+$/D',$value)===1?$value:null;}
    private static function timestamp(mixed $value):?string{if(is_int($value)&&$value>=0)return (string)$value;return is_string($value)&&preg_match('/^[0-9]{1,19}$/D',$value)===1?$value:null;}
}
