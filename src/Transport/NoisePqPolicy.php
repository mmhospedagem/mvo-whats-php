<?php
declare(strict_types=1);
namespace MVO\Transport;

use MVO\Crypto\MlKem512;

/** @internal Per-client downgrade policy; only a failed PQ handshake enables fallback. */
final class NoisePqPolicy
{
    private bool $fallback=false;
    public function __construct(public readonly ?string $mode,public readonly ?MlKem512 $kem)
    {
        NoisePq::validateMode($mode);
    }
    public function requireAvailable():void
    {
        if($this->mode==='enforce'&&$this->kem===null)throw new \RuntimeException('Enforced PQ Noise requires ML-KEM-512 through FFI/OpenSSL 3.5+');
    }
    public function forAttempt():?string
    {
        $this->requireAvailable();
        return $this->kem===null||$this->fallback?null:$this->mode;
    }
    public function handshakeFailed():bool
    {
        if($this->mode!=='enable')return false;
        $this->fallback=true;return true;
    }
    public function established():void { $this->fallback=false; }
}
