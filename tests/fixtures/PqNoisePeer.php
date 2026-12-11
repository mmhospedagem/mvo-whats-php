<?php
declare(strict_types=1);
namespace MVO\Tests\Fixtures;

use MVO\Crypto\{Crypto,MlKem512};
use MVO\Protocol\{BinaryCodec,BinaryNode,SchemaCodec};
use MVO\Transport\{FrameCodec,NoiseChannel,NoiseHandshake,WebSocket};

require_once __DIR__.'/NoisePeer.php';

/** Independent responder wire codec (WAProto schema), with actual ML-KEM on both sides. */
final class PqNoisePeer extends WebSocket
{
    public array $root;
    public array $server;
    public array $staticKem;
    public array $ephemeralKem;
    public array $hello=[];
    public array $received=[];
    public string $clientStatic='';
    public string $clientPayload='';
    public bool $closed=false;
    public bool $corruptCertificate=false;
    public bool $closeDuringHandshake=false;
    public ?string $helloPayload=null;
    public string $ciphertextSuffix='';
    public bool $corruptCiphertext=false;
    private array $queue=[];
    private FrameCodec $frames;
    private NoiseHandshake $handshake;
    private ?NoiseChannel $channel=null;
    private array $ephemeral;
    private int $phase=0;

    public function __construct(private readonly MlKem512 $kem,private readonly bool $fallback=false)
    {
        parent::__construct();$this->frames=new FrameCodec();
        $this->root=Crypto::x25519KeyPair();$this->server=Crypto::x25519KeyPair();
        $this->staticKem=$kem->keyPair();$this->ephemeralKem=$kem->keyPair();
        $this->ephemeral=Crypto::x25519KeyPair();
    }
    public function isConnected():bool { return !$this->closed; }
    public function close():void { $this->closed=true; }
    public function receive(float $timeoutSeconds=20.0):?string { return array_shift($this->queue); }
    private function frame(array $value):string { return $this->frames->encode(SchemaCodec::encode('HandshakeMessage',$value)); }
    private function success():void
    {
        $node=new BinaryNode('success',['static_pq_key'=>base64_encode($this->staticKem['public'])]);
        $this->queue[count($this->queue)-1].=$this->frames->encode($this->channel->encrypt((new BinaryCodec())->encode($node,true)));
    }
    public function enqueue(BinaryNode $node):void
    {
        $this->queue[]=$this->frames->encode($this->channel->encrypt((new BinaryCodec())->encode($node,true)));
    }
    public function send(string $wire):void
    {
        if($this->closed)throw new \RuntimeException('Peer closed');
        if($this->phase===0){
            if(substr($wire,0,4)!==FrameCodec::HEADER)throw new \RuntimeException('Invalid intro');
            $wire=substr($wire,4);
        }
        foreach($this->frames->push($wire)as$frame){
            if($this->phase===2){
                $node=(new BinaryCodec())->decode($this->channel->decrypt($frame),true);$this->received[]=$node;
                if($node->tag==='iq')$this->enqueue(new BinaryNode('iq',['id'=>$node->attrs['id'],'type'=>'result']));
                continue;
            }
            $message=SchemaCodec::decode('HandshakeMessage',$frame);
            if($this->phase===1){
                $finish=$message['clientFinish'];$ct=$finish['extendedCiphertext'];
                $this->handshake->authenticate($ct);$this->handshake->mixKey($this->kem->decapsulate($this->ephemeralKem['private'],$ct));
                $this->clientStatic=$this->handshake->decrypt($finish['static']);
                $this->handshake->mixKey(Crypto::x25519($this->ephemeral['private'],$this->clientStatic));
                $this->clientPayload=$this->handshake->decrypt($finish['payload']);
                $this->channel=$this->handshake->finish(false);$this->phase=2;
                $this->queue[]='';$this->success();
            }else{
                $this->hello=$ch=$message['clientHello'];$ik=($ch['pqMode']??0)===6;
                if(!$ik&&($ch['pqMode']??0)!==2)throw new \RuntimeException('Expected PQ mode');
                $name=$ik&&!$this->fallback?'Noise_IKkem-FS+X25519+MLKEM512+AESGCM256+SHA256':($ik?'Noise_XXkem-FSfallback_25519_MLKEM512_AESGCM_SHA256':'Noise_XXkem-FS_25519_MLKEM512_AESGCM_SHA256');
                $this->handshake=$hs=new NoiseHandshake($name);
                if($ik&&!$this->fallback){
                    $hs->authenticate($this->server['public']);$hs->authenticate($ch['ephemeral']);
                    if(strlen($ch['extendedCiphertext'])!==771||substr($ch['extendedCiphertext'],0,3)!=="\x01\x03\x00")throw new \RuntimeException('Invalid client ct TLV');
                    $ct=substr($ch['extendedCiphertext'],3);$hs->authenticate($ct);$hs->mixKey($this->kem->decapsulate($this->staticKem['private'],$ct));
                    if(strlen($ch['extendedEphemeral'])!==805||substr($ch['extendedEphemeral'],0,5)!=="\x03\x03\x22\x11\x00")throw new \RuntimeException('Invalid client key TLV');
                    $hs->authenticate(substr($ch['extendedEphemeral'],3));
                    $hs->mixKey(Crypto::x25519($this->server['private'],$ch['ephemeral']));
                    $combined=$hs->decrypt($ch['payload']);$this->clientStatic=substr($combined,0,32);$this->clientPayload=substr($combined,32);
                    $hs->mixKey(Crypto::x25519($this->server['private'],$this->clientStatic));
                    $hs->authenticate($this->ephemeral['public']);
                    $enc=$this->kem->encapsulate(substr($ch['extendedEphemeral'],5));
                    $hs->authenticate($enc['ciphertext']);$hs->mixKey($enc['secret']);
                    $hs->mixKey(Crypto::x25519($this->ephemeral['private'],$ch['ephemeral']));
                    $hs->mixKey(Crypto::x25519($this->ephemeral['private'],$this->clientStatic));
                    $ct=$enc['ciphertext'];if($this->corruptCiphertext)$ct[0]=$ct[0]^"\x01";
                    $this->queue[]=$this->frame(['serverHello'=>['ephemeral'=>$this->ephemeral['public'],'payload'=>$hs->encrypt('resume'),'extendedCiphertext'=>"\x04\x03\x00".$ct.$this->ciphertextSuffix]]);
                    $this->channel=$hs->finish(false);$this->phase=2;$this->success();
                }else{
                    $hs->authenticate($ch['ephemeral']);$hs->authenticate($this->ephemeral['public']);
                    $hs->mixKey(Crypto::x25519($this->ephemeral['private'],$ch['ephemeral']));
                    $static=$hs->encrypt($this->server['public']);$hs->mixKey(Crypto::x25519($this->server['private'],$ch['ephemeral']));
                    $intermediate=Crypto::x25519KeyPair();
                    $chain=NoisePeer::message([1=>NoisePeer::certificate(11,7,$this->server['public'],$intermediate['private']),2=>NoisePeer::certificate(7,0,$intermediate['public'],$this->root['private'])]);
                    if($this->corruptCertificate)$chain[strlen($chain)-1]=$chain[strlen($chain)-1]^"\x01";
                    $payload=$this->helloPayload??("\x01\x00\x08MLKEM512\x02\x03\x20".$this->ephemeralKem['public'].$chain);
                    $response=$this->frame(['serverHello'=>['ephemeral'=>$this->ephemeral['public'],'static'=>$static,'payload'=>$hs->encrypt($payload)]]);
                    $this->queue[]=substr($response,0,9);$this->queue[]=substr($response,9);$this->phase=1;
                }
            }
            if($this->phase===2&&$this->closeDuringHandshake)$this->closed=true;
        }
    }
}
