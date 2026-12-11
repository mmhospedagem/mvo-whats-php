<?php
declare(strict_types=1);
namespace MVO\Crypto;

/** Optional OpenSSL 3.5+ ML-KEM-512 provider through FFI. */
final class OpenSslMlKem512 implements MlKem512
{
    private readonly OpenSslKem $engine;
    /** @var array<string,self|null> */
    private static array $providers=[];
    public function __construct(string $library) { $this->engine=new OpenSslKem($library,'ML-KEM-512'); }
    public static function available():?self
    {
        $configured=getenv('MVO_MLKEM_LIBRARY');
        $library=$configured!==false&&$configured!==''?$configured:(PHP_OS_FAMILY==='Windows'?'libcrypto-3-x64.dll':'libcrypto.so.3');
        if(!array_key_exists($library,self::$providers)){
            try{self::$providers[$library]=new self($library);}
            catch(\Throwable){self::$providers[$library]=null;}
        }
        return self::$providers[$library];
    }
    public function keyPair():array { return $this->engine->keyPair(); }
    public function encapsulate(string $public):array { return $this->engine->encapsulate($public); }
    public function decapsulate(string $private,string $ciphertext):string { return $this->engine->decapsulate($private,$ciphertext); }
}
