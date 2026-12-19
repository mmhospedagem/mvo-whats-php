<?php
declare(strict_types=1);
namespace MVO\Message;

use MVO\Protocol\{BinaryNode,Jid,SchemaCodec};
use MVO\Service\MessagePublicationScheduler;

/** Native scheduled-message envelope (zapo #359). Keys stay in the private outbox. */
final class NativeScheduledContent
{
    /** @param array<string,mixed> $content */
    public static function validate(string $to,array $content,int $sendAt,?int $now=null,int $minDelay=600):void
    {
        $now??=time();
        if($sendAt<$now+$minDelay||$sendAt>$now+1209600)throw new \InvalidArgumentException('Native sendAt must be Unix seconds, 10 minutes to 14 days ahead');
        $jid=Jid::recipient($to)->canonical();
        if(!in_array($jid->server,['s.whatsapp.net','lid','g.us'],true)||$jid->device!==0)throw new \InvalidArgumentException('Native scheduling supports individual chats and groups only');
        if($jid->bare()==='13135550002@s.whatsapp.net')throw new \InvalidArgumentException('Native scheduling is unavailable for Meta AI');
        if(($content['viewOnce']??false)===true)throw new \InvalidArgumentException('View-once content cannot be scheduled');
        if(!in_array($content['type']??null,['text','image','video'],true))throw new \InvalidArgumentException('Native scheduling supports text, image and video only');
        MessagePublicationScheduler::validate($jid->bare(),$content,$sendAt,$now);
    }

    /** Retains the inner stanza/media attributes while replacing only the encrypted payload.
     * @param array<string,mixed> $built
     * @return array<string,mixed> */
    public static function seal(array $built,string $revealKeyId,int $sendAt):array
    {
        if(preg_match('/^[A-Za-z0-9_-]{8,128}$/D',$revealKeyId)!==1)throw new \InvalidArgumentException('Invalid reveal key ID');
        $inner=$built['proto'];$secret=$inner['messageContextInfo']['messageSecret']??random_bytes(32);
        if(!is_string($secret)||strlen($secret)!==32)throw new \InvalidArgumentException('Invalid scheduled message secret');
        $inner['messageContextInfo']['messageSecret']=$secret;
        $key=random_bytes(32);$iv=random_bytes(12);$tag='';
        $cipher=openssl_encrypt(SchemaCodec::encode('Message',$inner),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'',16);
        if($cipher===false)throw new \RuntimeException('Cannot seal scheduled message');
        $built['proto']=['conditionalRevealMessage'=>['conditionalRevealMessageType'=>'SCHEDULED_MESSAGE','encIv'=>$iv,'encPayload'=>$cipher.$tag,'revealKeyId'=>$revealKeyId],
            'messageContextInfo'=>['messageSecret'=>$secret]];
        $built['bytes']=SchemaCodec::encode('Message',$built['proto']);$built['secrets']['messageSecret']=$secret;
        $built['encAttrs']['decrypt-fail']='hide';
        $built['companionNodes'][]=new BinaryNode('meta',['type'=>'scheduled_message','st'=>(string)$sendAt],[new BinaryNode('key',['rkid'=>$revealKeyId],$key)]);
        return $built;
    }

    /** @param array<string,mixed> $built
     * @return array<string,mixed> */
    public static function cancellation(array $built,string $revealKeyId):array
    {
        $built['attrs']['edit']='7';$built['encAttrs']['decrypt-fail']='hide';
        $built['companionNodes'][]=new BinaryNode('meta',['type'=>'scheduled_message'],[new BinaryNode('key',['rkid'=>$revealKeyId])]);
        return $built;
    }
}
