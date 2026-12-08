<?php
declare(strict_types=1);
namespace MVO\Message;

/** Read-only projection of a reply; original IDs, JSON and message content are never rewritten. */
final class InteractiveResponse
{
    /** Accepts WAProto.Message or WebMessageInfo, including ordinary message wrappers.
     * @param array<string,mixed> $message
     * @return array<string,mixed>|null */
    public static function parse(array $message):?array
    {
        if(is_array($message['message']??null))$message=$message['message'];
        try{$message=ContentDecoder::unwrap($message)['message'];}
        catch(\UnexpectedValueException|\LengthException){return null;}
        foreach(['buttonsResponseMessage'=>'buttons','templateButtonReplyMessage'=>'template','listResponseMessage'=>'list','interactiveResponseMessage'=>'native_flow'] as $field=>$type){
            $reply=$message[$field]??null;if(!is_array($reply))continue;
            $context=is_array($reply['contextInfo']??null)?$reply['contextInfo']:[];
            $result=['type'=>$type,'id'=>null,'text'=>null,'quotedId'=>self::text($context['stanzaId']??null),
                'quotedParticipant'=>self::text($context['participant']??null),'quotedRemoteJid'=>self::text($context['remoteJid']??null)];
            if($type==='buttons'){
                $result['id']=self::text($reply['selectedButtonId']??null);$result['text']=self::text($reply['selectedDisplayText']??null);
            }elseif($type==='template'){
                $result['id']=self::text($reply['selectedId']??null);$result['text']=self::text($reply['selectedDisplayText']??null);
                $result['index']=self::index($reply['selectedIndex']??null);$result['carouselCardIndex']=self::index($reply['selectedCarouselCardIndex']??null);
            }elseif($type==='list'){
                $result['id']=self::text($reply['singleSelectReply']['selectedRowId']??null);$result['text']=self::text($reply['title']??null);
                $result['title']=$result['text'];$result['description']=self::text($reply['description']??null);
            }else{
                $flow=is_array($reply['nativeFlowResponseMessage']??null)?$reply['nativeFlowResponseMessage']:[];
                $result['name']=self::text($flow['name']??null);$result['version']=is_int($flow['version']??null)?$flow['version']:null;
                $result['text']=self::text($reply['body']['text']??null);$result['paramsJson']=self::text($flow['paramsJson']??null);$result['params']=null;
                if($result['paramsJson']!==null && strlen($result['paramsJson'])<=262144){
                    try{$result['params']=json_decode($result['paramsJson'],false,32,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);}
                    catch(\JsonException){}
                }
                if($result['params'] instanceof \stdClass)$result['id']=self::text($result['params']->id??null);
            }
            return $result;
        }
        return null;
    }
    private static function text(mixed $value):?string {return is_string($value)?$value:null;}
    private static function index(mixed $value):?int {return is_int($value)&&$value>=0?$value:null;}
}
