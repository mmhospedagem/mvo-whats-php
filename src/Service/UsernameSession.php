<?php
declare(strict_types=1);
namespace MVO\Service;

/** State shared by the profile facades of one connection. */
final class UsernameSession
{
    public readonly string $id;
    private bool $busy = false;

    public function __construct()
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $this->id = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * @template T
     * @param \Closure():T $operation
     * @return T
     */
    public function run(\Closure $operation): mixed
    {
        if ($this->busy) throw new \LogicException('A username operation is already in progress on this connection');
        $this->busy = true;
        try {
            return $operation();
        } finally {
            $this->busy = false;
        }
    }
}
