<?php
declare(strict_types=1);
namespace MVO\Service;

use MVO\Message\NativeScheduledContent;
use MVO\Protocol\{BinaryData,Jid};
use MVO\Signal\SignalStore;

/** Per-session ledger for schedules held by WhatsApp. Never retries an uncertain write. */
final class NativeMessageScheduler
{
    private const RECORDS='native-message-schedules-v1';
    private const PENDING='native-message-schedule-pending-v1';
    /** @var array<string,true> */
    private array $inFlight=[];
    public function __construct(private readonly SignalStore $store,private readonly \Closure $publish,private readonly \Closure $cancelPublication,
        private readonly \Closure $status,private readonly \Closure $resolve,private readonly ?\Closure $guard=null,private readonly ?\Closure $clock=null,private readonly ?\Closure $emit=null){}

    /** @return array<string,mixed> */
    public static function capabilities():array
    {
        return ['engine'=>'whatsapp_native','nativeCreationSupported'=>true,'contentTypes'=>['text','image','video'],'recipientTypes'=>['individual','group'],
            'requiresConnectedWorker'=>true,'requiresWorkerAtDelivery'=>false,'editable'=>false,'minDelaySeconds'=>600,'maxDelaySeconds'=>1209600,'maxPendingPerChat'=>30,'maxActiveSchedules'=>1000,'maxMediaBytes'=>33554432,'automaticRetry'=>false];
    }

    /** @param array<string,mixed> $content
     * @param \Closure(array<string,mixed>):array<string,mixed>|null $prepareContent Optional application media resolver, after durable reservation.
     * @return array<string,mixed> */
    public function schedule(string $to,array $content,int $sendAt,?string $id=null,?\Closure $prepareContent=null):array
    {
        ($this->guard)?->__invoke();$recipient=Jid::recipient($to)->canonical();
        if($recipient->device!==0)throw new \InvalidArgumentException('Native schedules target an account, not an individual device');
        $to=$recipient->bare();$id??='native-'.bin2hex(random_bytes(12));self::id($id);
        $fingerprint=hash('sha256',BinaryData::encode(self::canonical([$to,$content,$sendAt])));
        if(($old=$this->read($id))!==null){if(!hash_equals($old['fingerprint'],$fingerprint))throw new MessageScheduleConflict('Native schedule ID already used');return $this->get($id);}
        NativeScheduledContent::validate($to,$content,$sendAt,$this->now());
        $chat=($this->resolve)($to);NativeScheduledContent::validate($chat,$content,$sendAt,$this->now());
        $row=$this->store->transaction(function()use($id,$chat,$sendAt,$fingerprint,$content):array{
            if($this->read($id)!==null)throw new MessageScheduleConflict('Native schedule ID already reserved');
            // Bounded active index: history grows without making every creation scan the ledger.
            $pending=0;$total=0;
            foreach($this->store->entries(self::PENDING,1001)as$key=>$scheduleId){
                $r=$this->read($scheduleId);
                if($r===null||!$this->pending($r)){$this->store->delete(self::PENDING,(string)$key);continue;}
                ++$total;if($r['chatJid']===$chat)++$pending;
            }
            if($pending>=30||$total>=1000)throw new \LengthException('Native pending schedule capacity reached');
            $row=['id'=>$id,'engine'=>'whatsapp_native','chatJid'=>$chat,'sendAt'=>$sendAt,'contentType'=>$content['type'],'state'=>'publishing',
                'messageId'=>self::messageId(),'revealKeyId'=>bin2hex(random_bytes(16)),'createdAt'=>$this->now(),'updatedAt'=>$this->now(),
                'cancelMessageId'=>null,'failure'=>null,'fingerprint'=>$fingerprint];$this->save($row);return $row;
        });
        // ID and revealKeyId are durable before media upload, encryption or transport.
        $this->inFlight[$id]=true;
        try{($this->publish)($chat,$prepareContent===null?$content:$prepareContent($content),['messageId'=>$row['messageId'],'revealKeyId'=>$row['revealKeyId'],'sendAt'=>$sendAt]);}
        catch(\Throwable){/* The private outbox determines whether a write was refused or uncertain. */}
        finally{unset($this->inFlight[$id]);}
        $row=$this->refresh($row,true);$this->save($row);($this->emit)?->__invoke($this->publicRecord($row));return $this->publicRecord($row);
    }

    /** @return array<string,mixed> */
    public function cancel(string $id):array
    {
        ($this->guard)?->__invoke();$row=$this->get($id)??throw new \OutOfBoundsException('Unknown native schedule');
        if($row['cancelMessageId']!==null||$row['state']==='canceled')return $row;
        if(!in_array($row['state'],['scheduled','unknown'],true)||$row['sendAt']<=$this->now())throw new \LogicException('Native schedule cannot be canceled in this state');
        $row=$this->read($id);$row['cancelMessageId']=self::messageId();$row['state']='canceling';$row['updatedAt']=$this->now();$this->save($row);
        $this->inFlight[$id]=true;
        try{($this->cancelPublication)($row['chatJid'],['messageId'=>$row['cancelMessageId'],'targetId'=>$row['messageId'],'revealKeyId'=>$row['revealKeyId']]);}
        catch(\Throwable){}
        finally{unset($this->inFlight[$id]);}
        $row=$this->refresh($row,true);$this->save($row);($this->emit)?->__invoke($this->publicRecord($row));return $this->publicRecord($row);
    }

    /** @return array<string,mixed>|null */
    public function get(string $id):?array
    {
        ($this->guard)?->__invoke();self::id($id);$row=$this->read($id);if($row===null)return null;
        if(!isset($this->inFlight[$id])){$fresh=$this->refresh($row);if($fresh!==$row){$this->save($fresh);$row=$fresh;}}
        return $this->publicRecord($row);
    }
    /** @return list<array<string,mixed>> */
    public function list(int $limit=50,string $after='',?string $chat=null):array
    {
        ($this->guard)?->__invoke();if($limit<1||$limit>100)throw new \InvalidArgumentException('Invalid native schedule page size');if($after!=='')self::id($after);
        if($chat!==null)$chat=Jid::recipient($chat)->canonical()->bare();$items=[];
        do{$page=$this->store->entries(self::RECORDS,100,$after);foreach($page as$id=>$bytes){$after=(string)$id;$row=$this->get((string)$id);if($chat===null||$row['chatJid']===$chat)$items[]=$row;if(count($items)===$limit)return $items;}}while(count($page)===100);
        return $items;
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed> */
    private function refresh(array $row,bool $completedAttempt=false):array
    {
        $cancel=$row['cancelMessageId']!==null;$status=($this->status)($cancel?$row['cancelMessageId']:$row['messageId']);
        if($cancel){$original=($this->status)($row['messageId']);if(in_array($original['status']??null,['delivered','read','played'],true)){$row['state']=$original['status'];$row['failure']=null;return $row;}}
        $wire=$status['status']??null;$next=$row['state'];
        if($status!==null&&!$cancel&&is_string($status['to']??null))$row['chatJid']=$status['to'];
        if(in_array($wire,['server_ack','delivered','read','played'],true)){$next=$cancel?'canceled':($wire==='server_ack'?'scheduled':$wire);$row['failure']=null;}
        elseif($wire==='rejected'){$next=$cancel?'cancel_failed':'failed';$row['failure']=['code'=>'server_rejected','serverCode'=>$status['serverCode']??null];}
        elseif($completedAttempt||in_array($row['state'],['publishing','canceling'],true)){
            // After restart, absence of an outbox is also uncertain: never replay the operation.
            $next=$cancel?'cancel_unknown':'unknown';$row['failure']=['code'=>'outcome_unknown','serverCode'=>null];
            if($completedAttempt&&$status===null){$next=$cancel?'cancel_failed':'failed';$row['failure']['code']='preparation_failed';}
        }
        if($next!==$row['state']){$row['state']=$next;$row['updatedAt']=$this->now();}return $row;
    }
    /** @return array<string,mixed>|null */
    private function read(string $id):?array{$bytes=$this->store->get(self::RECORDS,$id);return $bytes===null?null:BinaryData::decode($bytes);}
    /** @param array<string,mixed> $row */
    private function save(array $row):void
    {
        $this->store->transaction(function()use($row):void{
            $this->store->set(self::RECORDS,$row['id'],BinaryData::encode($row));$key=sprintf('%012d',$row['sendAt']).':'.$row['id'];
            if($this->pending($row))$this->store->set(self::PENDING,$key,$row['id']);else $this->store->delete(self::PENDING,$key);
        });
    }
    /** @param array<string,mixed> $row */
    private function pending(array $row):bool{return $row['sendAt']>$this->now()&&!in_array($row['state'],['failed','canceled','delivered','read','played'],true);}
    /** @param array<string,mixed> $row
     * @return array<string,mixed> */
    private function publicRecord(array $row):array{unset($row['fingerprint']);return $row;}
    private function now():int{return $this->clock===null?time():($this->clock)();}
    private static function messageId():string{return '3EB0'.strtoupper(bin2hex(random_bytes(9)));}
    private static function id(string $id):void{if(preg_match('/^[A-Za-z0-9_-]{1,80}$/D',$id)!==1)throw new \InvalidArgumentException('Invalid native schedule ID');}
    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed> */
    private static function canonical(array $value):array{if(!array_is_list($value))ksort($value);foreach($value as$key=>$item)if(is_array($item))$value[$key]=self::canonical($item);return $value;}
}
