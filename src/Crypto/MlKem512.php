<?php
declare(strict_types=1);
namespace MVO\Crypto;

/** ML-KEM-512 for Noise only; not interchangeable with Signal ML-KEM-1024. */
interface MlKem512
{
    public const PUBLIC_BYTES=800;
    public const CIPHERTEXT_BYTES=768;
    public const SECRET_BYTES=32;
    /** @return array{public:string,private:string} */
    public function keyPair():array;
    /** @return array{ciphertext:string,secret:string} */
    public function encapsulate(string $public):array;
    public function decapsulate(string $private,string $ciphertext):string;
}
