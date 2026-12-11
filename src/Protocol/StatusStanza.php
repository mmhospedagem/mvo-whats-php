<?php
declare(strict_types=1);
namespace MVO\Protocol;

/** Native status envelope rules. Transport acknowledgement never marks a publication viewed.
 * @internal
 */
final class StatusStanza
{
    public static function ack(BinaryNode $node,?string $error=null):?BinaryNode
    {
        $id=$node->attrs['id']??'';$from=$node->attrs['from']??'';
        if($node->tag!=='status'||$id===''||$from==='')return null;
        $type=$node->attrs['type']??'';$newsletter=str_ends_with($from,'@newsletter');
        if($error===null&&$type==='')$error=$newsletter?'500':'490';
        $attrs=['class'=>'status','id'=>$id,'to'=>$from];
        if($type!=='')$attrs['type']=$type;
        $participant=$node->attrs['participant']??'';
        if($participant!==''&&(!$newsletter||$error!==null))$attrs['participant']=$participant;
        if($error!==null)$attrs['error']=$error;
        return new BinaryNode('ack',$attrs);
    }

    public static function canProcess(BinaryNode $node):bool
    {
        return $node->tag==='status'&&($node->attrs['id']??'')!==''&&($node->attrs['from']??'')!==''
            &&($node->attrs['type']??'')!==''&&!str_ends_with($node->attrs['from'],'@newsletter');
    }

    /** Delivery class follows the address/meta context; ACK class follows only the node tag. */
    public static function isContext(BinaryNode $node):bool
    {
        $from=$node->attrs['from']??'';
        if($from==='status@broadcast')return true;
        return str_ends_with($from,'@g.us')&&($node->tag==='status'||($node->child('meta')?->attrs['is_group_status']??null)==='true');
    }
}
