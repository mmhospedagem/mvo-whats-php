<?php
declare(strict_types=1);
namespace MVO\Crypto;

/** ML-KEM-1024 (FIPS 203). Private keys are opaque PKCS#8 DER, never wire data. */
interface MlKem
{
    public const PUBLIC_BYTES=1568;
    public const CIPHERTEXT_BYTES=1568;
    public const SECRET_BYTES=32;
    /** @return array{public:string,private:string} */
    public function keyPair():array;
    /** @return array{ciphertext:string,secret:string} */
    public function encapsulate(string $public):array;
    public function decapsulate(string $private,string $ciphertext):string;
}
