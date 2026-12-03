<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use MVO\WaClient;

// Use a paired session whose persistent worker is stopped. The session lock stays exclusive.
// php examples/native-schedule.php --session=demo --id=reminder-1 --to=5511999999999 --at=UNIX_SECONDS --text="Lembrete"
// php examples/native-schedule.php --session=demo --id=reminder-1 --get
// php examples/native-schedule.php --session=demo --id=reminder-1 --cancel
$options=getopt('',['session:','id:','to:','at:','text:','get','cancel']);
if(!is_string($options['id']??null)||(!isset($options['get'])&&!isset($options['cancel'])&&(!is_string($options['to']??null)||!is_string($options['text']??null)||!ctype_digit((string)($options['at']??''))))){
    fwrite(STDERR,"Use --session=SESSAO --id=ID with --to=NUMERO --at=UNIX_SECONDS --text=TEXTO, --get or --cancel.\n");exit(2);
}
$client=new WaClient((string)($options['session']??'default'));$exitCode=0;
try{
    $client->connect();$deadline=microtime(true)+60;
    while(!$client->isConnected()&&microtime(true)<$deadline&&!in_array($client->getState(),['logged_out','stopped','disconnected'],true))$client->poll(.25);
    if(!$client->isConnected())throw new RuntimeException('Pair the session first, then run this example without another active worker.');
    $native=$client->nativeMessageSchedules();$id=$options['id'];
    $result=isset($options['get'])?$native->get($id):(isset($options['cancel'])?$native->cancel($id):$native->schedule($options['to'],['type'=>'text','text'=>$options['text']],(int)$options['at'],$id));
    echo json_encode($result,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $error){fwrite(STDERR,$error->getMessage().PHP_EOL);$exitCode=1;}
finally{$client->disconnect();}
exit($exitCode);
