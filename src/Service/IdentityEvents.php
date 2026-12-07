<?php
declare(strict_types=1);
namespace MVO\Service;

use MVO\Protocol\{BinaryNode,Jid};

/** Strict server identity notifications; observations never authorize moving a Signal ratchet. */
final class IdentityEvents
{
    /** @return array<string,mixed>|null */
    public static function numberChange(BinaryNode $node):?array
    {
        if($node->tag!=='notification'||($node->attrs['type']??null)!=='contacts'||!self::server($node))return null;
        $children=ServiceTransport::children($node);if(count($children)!==1||$children[0]->tag!=='modify'||$children[0]->content!==null)return null;
        $attrs=$children[0]->attrs;
        try{
            $old=self::address($attrs['old']??null,'s.whatsapp.net');$new=self::address($attrs['new']??null,'s.whatsapp.net');
            $oldLid=array_key_exists('old_lid',$attrs)?self::address($attrs['old_lid'],'lid'):null;
            $newLid=array_key_exists('new_lid',$attrs)?self::address($attrs['new_lid'],'lid'):null;
        }catch(\InvalidArgumentException){return null;}
        return ['stanzaId'=>$node->attrs['id'],'oldPhoneJid'=>$old,'newPhoneJid'=>$new,'oldLidJid'=>$oldLid,'newLidJid'=>$newLid];
    }
    /** @param array<string,mixed> $data
     * @return array<string,mixed>|null */
    public static function usernameChange(BinaryNode $node,array $data):?array
    {
        if(!self::server($node)||!is_array($data['xwa2_notify_username_on_change']??null))return null;
        $change=$data['xwa2_notify_username_on_change'];
        try{$lid=self::address($change['lid']??null,'lid');}catch(\InvalidArgumentException){return null;}
        $username=$change['username']??null;
        if(!is_string($username)||($username!==''&&self::username($username)===null))return null;
        return ['stanzaId'=>$node->attrs['id'],'lidJid'=>$lid,'username'=>$username===''?null:self::username($username)];
    }
    public static function username(mixed $value):?string
    {
        if(!is_string($value)||$value===''||strlen($value)>33)return null;
        try{$parsed=ProfileService::parseUsername($value);return $parsed['key']===null?$parsed['username']:null;}catch(\InvalidArgumentException){return null;}
    }
    private static function server(BinaryNode $node):bool{return ($node->attrs['from']??null)==='s.whatsapp.net'&&is_string($node->attrs['id']??null)&&$node->attrs['id']!==''&&strlen($node->attrs['id'])<=256;}
    private static function address(mixed $value,string $server):string
    {
        if(!is_string($value)||strlen($value)>128)throw new \InvalidArgumentException('Invalid identity');
        $jid=Jid::parse($value);if($jid->server!==$server||$jid->device!==0||!ctype_digit($jid->user))throw new \InvalidArgumentException('Invalid identity');return $jid->bare();
    }
}
