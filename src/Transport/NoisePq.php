<?php
declare(strict_types=1);
namespace MVO\Transport;

use MVO\Crypto\{Crypto,MlKem512};

/** @internal Strict codecs for the WhatsApp ML-KEM-512 Noise extension. */
final class NoisePq
{
    public const XX='Noise_XXkem-FS_25519_MLKEM512_AESGCM_SHA256';
    public const IK='Noise_IKkem-FS+X25519+MLKEM512+AESGCM256+SHA256';
    public const FALLBACK='Noise_XXkem-FSfallback_25519_MLKEM512_AESGCM_SHA256';

    public static function validateMode(?string $mode):void
    {
        if($mode!==null&&!in_array($mode,['enable','enforce'],true))throw new \InvalidArgumentException('noisePq must be null, enable or enforce');
    }
    /** @return array{public:string,certificate:string} */
    public static function serverHello(string $payload):array
    {
        if(strlen($payload)<814)throw new \UnexpectedValueException('PQ Noise server hello payload too short');
        if(substr($payload,0,14)!=="\x01\x00\x08MLKEM512\x02\x03\x20")throw new \UnexpectedValueException('Invalid PQ Noise server hello TLV');
        return ['public'=>substr($payload,14,800),'certificate'=>substr($payload,814)];
    }
    public static function clientCiphertext(string $ciphertext):string
    {
        Crypto::length($ciphertext,MlKem512::CIPHERTEXT_BYTES);
        return "\x01\x03\x00".$ciphertext;
    }
    /** @return array{tlv:string,hash:string} */
    public static function clientEphemeral(string $public):array
    {
        Crypto::length($public,MlKem512::PUBLIC_BYTES);$hash="\x11\x00".$public;
        return ['tlv'=>"\x03\x03\x22".$hash,'hash'=>$hash];
    }
    public static function serverCiphertext(string $tlv):string
    {
        if(strlen($tlv)<771||substr($tlv,0,3)!=="\x04\x03\x00")throw new \UnexpectedValueException('Invalid PQ Noise server ciphertext TLV');
        return substr($tlv,3,768);
    }
    /** The success key, not the ephemeral ServerHello key, is safe to persist for IK. */
    public static function successKey(?string $value):?string
    {
        if($value===null||preg_match('/^[A-Za-z0-9+\/]+={0,2}$/D',$value)!==1)return null;
        $key=base64_decode($value,true);
        if($key===false||strlen($key)!==800)return null;
        $canonical=base64_encode($key);
        return $value===$canonical||$value===rtrim($canonical,'=')?$key:null;
    }
}
