<?php
declare(strict_types=1);
namespace MVO\Crypto;

/** @internal Shared OpenSSL engine; the public adapters keep 512 and 1024 type-separated. */
final class OpenSslKem
{
    private readonly string $spki;
    private readonly int $publicBytes;
    private readonly int $ciphertextBytes;
    private readonly \FFI $ffi;

    public function __construct(string $library, private readonly string $algorithm)
    {
        [$this->publicBytes,$this->ciphertextBytes,$this->spki]=match($algorithm){
            'ML-KEM-512'=>[800,768,'30820332300b06096086480165030404010382032100'],
            'ML-KEM-1024'=>[1568,1568,'30820632300b06096086480165030404030382062100'],
            default=>throw new \InvalidArgumentException('Unsupported ML-KEM algorithm'),
        };
        if(!extension_loaded('FFI'))throw new \RuntimeException('ML-KEM requires FFI and OpenSSL 3.5 or later');
        $this->ffi=\FFI::cdef(<<<'C'
typedef struct evp_pkey_st EVP_PKEY;
typedef struct evp_pkey_ctx_st EVP_PKEY_CTX;
typedef struct pkcs8_priv_key_info_st PKCS8_PRIV_KEY_INFO;
EVP_PKEY_CTX *EVP_PKEY_CTX_new_from_name(void *, const char *, const char *);
EVP_PKEY_CTX *EVP_PKEY_CTX_new_from_pkey(void *, EVP_PKEY *, const char *);
void EVP_PKEY_CTX_free(EVP_PKEY_CTX *);
void EVP_PKEY_free(EVP_PKEY *);
int EVP_PKEY_keygen_init(EVP_PKEY_CTX *);
int EVP_PKEY_is_a(const EVP_PKEY *, const char *);
int EVP_PKEY_generate(EVP_PKEY_CTX *, EVP_PKEY **);
int EVP_PKEY_encapsulate_init(EVP_PKEY_CTX *, const void *);
int EVP_PKEY_encapsulate(EVP_PKEY_CTX *, unsigned char *, size_t *, unsigned char *, size_t *);
int EVP_PKEY_decapsulate_init(EVP_PKEY_CTX *, const void *);
int EVP_PKEY_decapsulate(EVP_PKEY_CTX *, unsigned char *, size_t *, const unsigned char *, size_t);
int i2d_PUBKEY(const EVP_PKEY *, unsigned char **);
EVP_PKEY *d2i_PUBKEY(EVP_PKEY **, const unsigned char **, long);
PKCS8_PRIV_KEY_INFO *EVP_PKEY2PKCS8(const EVP_PKEY *);
EVP_PKEY *EVP_PKCS82PKEY(const PKCS8_PRIV_KEY_INFO *);
int i2d_PKCS8_PRIV_KEY_INFO(const PKCS8_PRIV_KEY_INFO *, unsigned char **);
PKCS8_PRIV_KEY_INFO *d2i_PKCS8_PRIV_KEY_INFO(PKCS8_PRIV_KEY_INFO **, const unsigned char **, long);
void PKCS8_PRIV_KEY_INFO_free(PKCS8_PRIV_KEY_INFO *);
C, $library);
        $context=$this->pointer('EVP_PKEY_CTX_new_from_name',null,$this->algorithm,null);
        if(self::missing($context))throw new \RuntimeException('OpenSSL provider does not support '.$this->algorithm);
        $this->release('EVP_PKEY_CTX_free',$context);
    }

    /** @return array{public:string,private:string} */
    public function keyPair():array
    {
        $context=$this->pointer('EVP_PKEY_CTX_new_from_name',null,$this->algorithm,null);
        if(self::missing($context))throw new \RuntimeException('ML-KEM key generation unavailable');
        $keys=$this->ffi->new('EVP_PKEY *[1]');$info=null;
        try{
            self::ok($this->integer('EVP_PKEY_keygen_init',$context));self::ok($this->integer('EVP_PKEY_generate',$context,$keys));
            $length=$this->integer('i2d_PUBKEY',$keys[0],null);self::ok($length);
            $public=$this->ffi->new('unsigned char['.$length.']');$pointer=$this->ffi->new('unsigned char *[1]');$pointer[0]=\FFI::addr($public[0]);
            self::ok($this->integer('i2d_PUBKEY',$keys[0],$pointer));$der=\FFI::string($public,$length);$prefix=hex2bin($this->spki);
            if(!str_starts_with($der,$prefix)||strlen($der)!==strlen($prefix)+$this->publicBytes)throw new \UnexpectedValueException('Unexpected ML-KEM public key encoding');
            $info=$this->pointer('EVP_PKEY2PKCS8',$keys[0]);if(self::missing($info))throw new \RuntimeException('ML-KEM private key export failed');
            $length=$this->integer('i2d_PKCS8_PRIV_KEY_INFO',$info,null);if($length<1||$length>8192)throw new \UnexpectedValueException('Unexpected ML-KEM private key encoding');
            $private=$this->ffi->new('unsigned char['.$length.']');$pointer[0]=\FFI::addr($private[0]);self::ok($this->integer('i2d_PKCS8_PRIV_KEY_INFO',$info,$pointer));
            try{return ['public'=>substr($der,strlen($prefix)),'private'=>\FFI::string($private,$length)];}
            finally{\FFI::memset($private,0,$length);}
        }finally{
            if(!self::missing($info))$this->release('PKCS8_PRIV_KEY_INFO_free',$info);
            if(!self::missing($keys[0]))$this->release('EVP_PKEY_free',$keys[0]);$this->release('EVP_PKEY_CTX_free',$context);
        }
    }

    /** @return array{ciphertext:string,secret:string} */
    public function encapsulate(string $public):array
    {
        Crypto::length($public,$this->publicBytes);$der=hex2bin($this->spki).$public;$buffer=$this->bytes($der);$pointer=$this->ffi->new('const unsigned char *[1]');$pointer[0]=\FFI::addr($buffer[0]);
        $key=$this->pointer('d2i_PUBKEY',null,$pointer,strlen($der));if(self::missing($key))throw new \UnexpectedValueException('Invalid ML-KEM public key');
        $context=$this->pointer('EVP_PKEY_CTX_new_from_pkey',null,$key,null);
        try{
            if(self::missing($context))throw new \RuntimeException('ML-KEM encapsulation unavailable');
            self::ok($this->integer('EVP_PKEY_encapsulate_init',$context,null));$ct=$this->ffi->new('unsigned char['.$this->ciphertextBytes.']');$secret=$this->ffi->new('unsigned char[32]');$ctLength=$this->ffi->new('size_t[1]');$ctLength[0]=$this->ciphertextBytes;$secretLength=$this->ffi->new('size_t[1]');$secretLength[0]=32;
            try{
                self::ok($this->integer('EVP_PKEY_encapsulate',$context,$ct,$ctLength,$secret,$secretLength));self::requireSize($ctLength[0],$this->ciphertextBytes);self::requireSize($secretLength[0],32);
                return ['ciphertext'=>\FFI::string($ct,$this->ciphertextBytes),'secret'=>\FFI::string($secret,32)];
            }finally{\FFI::memset($secret,0,32);}
        }finally{if(!self::missing($context))$this->release('EVP_PKEY_CTX_free',$context);$this->release('EVP_PKEY_free',$key);}
    }

    public function decapsulate(string $private,string $ciphertext):string
    {
        Crypto::length($ciphertext,$this->ciphertextBytes);if($private===''||strlen($private)>8192)throw new \InvalidArgumentException('Invalid ML-KEM private key length');
        $buffer=$this->bytes($private);$pointer=$this->ffi->new('const unsigned char *[1]');$pointer[0]=\FFI::addr($buffer[0]);$info=$this->pointer('d2i_PKCS8_PRIV_KEY_INFO',null,$pointer,strlen($private));$key=null;$context=null;
        try{
            if(self::missing($info))throw new \UnexpectedValueException('Invalid ML-KEM private key encoding');$key=$this->pointer('EVP_PKCS82PKEY',$info);if(self::missing($key))throw new \UnexpectedValueException('Invalid ML-KEM private key');
            if($this->integer('EVP_PKEY_is_a',$key,$this->algorithm)!==1)throw new \UnexpectedValueException('ML-KEM private key algorithm mismatch');
            $context=$this->pointer('EVP_PKEY_CTX_new_from_pkey',null,$key,null);if(self::missing($context))throw new \RuntimeException('ML-KEM decapsulation unavailable');
            self::ok($this->integer('EVP_PKEY_decapsulate_init',$context,null));$secret=$this->ffi->new('unsigned char[32]');$length=$this->ffi->new('size_t[1]');$length[0]=32;$ct=$this->bytes($ciphertext);
            try{self::ok($this->integer('EVP_PKEY_decapsulate',$context,$secret,$length,$ct,$this->ciphertextBytes));self::requireSize($length[0],32);return \FFI::string($secret,32);}
            finally{\FFI::memset($secret,0,32);}
        }finally{
            \FFI::memset($buffer,0,strlen($private));if(!self::missing($context))$this->release('EVP_PKEY_CTX_free',$context);if(!self::missing($key))$this->release('EVP_PKEY_free',$key);if(!self::missing($info))$this->release('PKCS8_PRIV_KEY_INFO_free',$info);
        }
    }
    private function pointer(string $name,mixed ...$arguments):?\FFI\CData
    {
        $value=$this->ffi->{$name}(...$arguments);if($value!==null&&!$value instanceof \FFI\CData)throw new \UnexpectedValueException('Invalid OpenSSL pointer result');return $value;
    }
    private function integer(string $name,mixed ...$arguments):int
    {
        $value=$this->ffi->{$name}(...$arguments);if(!is_int($value))throw new \UnexpectedValueException('Invalid OpenSSL integer result');return $value;
    }
    private function release(string $name,?\FFI\CData $pointer):void{$this->ffi->{$name}($pointer);}
    private static function requireSize(int $actual,int $expected):void{if($actual!==$expected)throw new \UnexpectedValueException('Invalid native output size');}
    private function bytes(string $value):\FFI\CData{$buffer=$this->ffi->new('unsigned char['.strlen($value).']');\FFI::memcpy($buffer,$value,strlen($value));return $buffer;}
    private static function missing(?\FFI\CData $pointer):bool{return $pointer===null||\FFI::isNull($pointer);}
    private static function ok(int $result):void{if($result<=0)throw new \RuntimeException('OpenSSL ML-KEM operation failed');}
}
