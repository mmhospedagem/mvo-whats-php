<?php
declare(strict_types=1);
namespace MVO\Message;

/** Structured authoring without changing the established business envelope or message version. */
final class NativeFlowButton
{
    public const TYPES=['quick_reply','cta_url','cta_call','cta_copy','single_select','send_location'];

    /** @param array<string,mixed> $button
     * @return array{name:string,buttonParamsJson:string} */
    public static function build(array $button):array
    {
        if(!array_key_exists('type',$button)){
            self::keys($button,['name','params','buttonParamsJson']);$name=self::text($button['name']??null,'name');
            if(array_key_exists('params',$button) && array_key_exists('buttonParamsJson',$button))throw new \InvalidArgumentException('Choose params or buttonParamsJson');
            if(array_key_exists('buttonParamsJson',$button)){
                $json=self::text($button['buttonParamsJson'],'buttonParamsJson',262144);
                try{$params=json_decode($json,false,32,JSON_THROW_ON_ERROR);}
                catch(\JsonException $error){throw new \InvalidArgumentException('buttonParamsJson must be valid object JSON',0,$error);}
                if(!$params instanceof \stdClass)throw new \InvalidArgumentException('buttonParamsJson must contain an object');
                return ['name'=>$name,'buttonParamsJson'=>$json];
            }
            $params=$button['params']??[];
            if(!is_array($params) || ($params!==[] && array_is_list($params)))throw new \InvalidArgumentException('params must be an object-shaped array');
        }else{
            $name=$button['type'];
            $fields=match($name){
                'quick_reply'=>['type','text','id'],'cta_url'=>['type','text','url','merchantUrl'],
                'cta_call'=>['type','text','phoneNumber'],'cta_copy'=>['type','text','code'],
                'single_select'=>['type','title','sections'],'send_location'=>['type','text'],
                default=>throw new \InvalidArgumentException('Unsupported structured native-flow button type'),
            };
            self::keys($button,$fields);$params=[];
            if($name!=='single_select' && ($name!=='send_location' || array_key_exists('text',$button)))$params['display_text']=self::text($button['text']??null,'text',80);
            if($name==='quick_reply')$params['id']=self::text($button['id']??null,'id',256);
            elseif($name==='cta_url'){
                $params['url']=self::url($button['url']??null);
                if(array_key_exists('merchantUrl',$button))$params['merchant_url']=self::url($button['merchantUrl']);
            }elseif($name==='cta_call'){
                $phone=self::text($button['phoneNumber']??null,'phoneNumber',16);
                if(preg_match('/^\+?[1-9][0-9]{6,14}$/D',$phone)!==1)throw new \InvalidArgumentException('phoneNumber must be an international phone number');
                $params['phone_number']=$phone;
            }elseif($name==='cta_copy')$params['copy_code']=self::text($button['code']??null,'code',256);
            elseif($name==='single_select')$params=['title'=>self::text($button['title']??null,'title',80),'sections'=>self::sections($button['sections']??null)];
        }
        try{$json=json_encode((object)$params,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
        catch(\JsonException $error){throw new \InvalidArgumentException('Native-flow params cannot be encoded',0,$error);}
        if(strlen($json)>262144)throw new \LengthException('Native-flow button parameters exceed 256 KiB');
        return ['name'=>$name,'buttonParamsJson'=>$json];
    }

    /** Advisory compatibility checks; does not reject raw or previously valid payloads.
     * @param list<array<string,mixed>> $buttons
     * @return list<array{code:string,count:int,limit:int,message:string}> */
    public static function diagnostics(array $buttons):array
    {
        $count=count($buttons);if($count===0)return [];
        $quick=count(array_filter($buttons,static fn(array $button):bool=>($button['name']??null)==='quick_reply'));
        $warnings=[];$limit=$quick===$count?10:3;
        if($quick>0 && $quick<$count)$warnings[]=['code'=>'mixed_button_groups','count'=>$count,'limit'=>$limit,'message'=>'Quick replies mixed with other actions may not render on WhatsApp clients.'];
        if($count>$limit)$warnings[]=['code'=>'button_count_exceeded','count'=>$count,'limit'=>$limit,'message'=>'Use up to 10 quick replies or 3 other actions for better client compatibility.'];
        return $warnings;
    }

    /** @return list<array<string,mixed>> */
    private static function sections(mixed $sections):array
    {
        if(!is_array($sections) || !array_is_list($sections) || $sections===[] || count($sections)>100)throw new \InvalidArgumentException('single_select requires 1 to 100 sections');
        $result=[];$ids=[];$count=0;
        foreach($sections as $section){
            if(!is_array($section))throw new \InvalidArgumentException('List section must be an object');
            self::keys($section,['title','highlightLabel','rows']);$out=[];
            if(array_key_exists('title',$section))$out['title']=self::text($section['title'],'section title',256);
            if(array_key_exists('highlightLabel',$section))$out['highlight_label']=self::text($section['highlightLabel'],'highlightLabel',256);
            $rows=$section['rows']??null;if(!is_array($rows) || !array_is_list($rows) || $rows===[])throw new \InvalidArgumentException('List section requires rows');
            $out['rows']=[];
            foreach($rows as $row){
                if(++$count>100 || !is_array($row))throw new \InvalidArgumentException('single_select supports at most 100 rows');
                self::keys($row,['id','title','description','header']);$id=self::text($row['id']??null,'row id',256);
                if(isset($ids[$id]))throw new \InvalidArgumentException('Duplicate single_select row ID');$ids[$id]=true;
                $item=['id'=>$id,'title'=>self::text($row['title']??null,'row title',256)];
                foreach(['description','header'] as $field)if(array_key_exists($field,$row))$item[$field]=self::text($row[$field],$field,4096,true);
                $out['rows'][]=$item;
            }
            $result[]=$out;
        }
        return $result;
    }
    /** @param array<string,mixed> $value
     * @param list<string> $allowed */
    private static function keys(array $value,array $allowed):void {foreach($value as $key=>$_)if(!in_array($key,$allowed,true))throw new \InvalidArgumentException('Unknown native-flow button field '.$key);}
    private static function text(mixed $value,string $field,int $max=4096,bool $empty=false):string
    {
        if(!is_string($value) || (!$empty && trim($value)==='') || strlen($value)>$max || preg_match('//u',$value)!==1)throw new \InvalidArgumentException($field.' must be bounded UTF-8 text');
        return $value;
    }
    private static function url(mixed $value):string
    {
        $url=self::text($value,'url',2048);$parts=parse_url($url);
        if(filter_var($url,FILTER_VALIDATE_URL)===false || !is_array($parts) || !in_array(strtolower($parts['scheme']??''),['http','https'],true) || isset($parts['user']) || isset($parts['pass']))throw new \InvalidArgumentException('Button URL must be HTTP(S) without embedded credentials');
        return $url;
    }
}
