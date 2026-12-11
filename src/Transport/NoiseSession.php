<?php
declare(strict_types=1);

namespace MVO\Transport;

use MVO\Crypto\{Crypto,MlKem512,OpenSslMlKem512};
use MVO\Protocol\BinaryCodec;
use MVO\Protocol\BinaryNode;
use MVO\Protocol\Protobuf;

/** Authenticated classic/PQ Noise XX, persisted-static IK resume and XXfallback. */
final class NoiseSession implements NodeSession
{
    private FrameCodec $frames;
    private BinaryCodec $binary;
    private ?NoiseChannel $channel = null;
    /** @var list<string> */
    private array $inbox = [];
    private bool $started = false;
    private bool $closed = false;

    public function __construct(
        private readonly WebSocket $socket,
        private readonly float $handshakeTimeoutSeconds = 20.0,
        private readonly ?string $rootPublicKey = null,
        private readonly int $rootSerial = 0,
        private readonly ?string $serverStaticKey = null,
        private readonly ?string $routingInfo = null,
        private ?string $pqMode = null,
        private ?string $serverStaticPqKey = null,
        private ?MlKem512 $kem = null,
    ) {
        if (!is_finite($handshakeTimeoutSeconds) || $handshakeTimeoutSeconds <= 0) throw new \InvalidArgumentException('Invalid Noise handshake timeout');
        $this->configurePq($pqMode,$serverStaticPqKey,$kem);
        if ($serverStaticKey !== null) Crypto::length($serverStaticKey,32);
        if ($routingInfo !== null && strlen($routingInfo)>65535) throw new \LengthException('Routing info too large');
        $routing = $routingInfo === null || $routingInfo === '' ? '' : "ED\x00\x01".substr(pack('N',strlen($routingInfo)),1).$routingInfo;
        $this->frames = new FrameCodec($routing.FrameCodec::HEADER);
        $this->binary = new BinaryCodec();
    }

    /** Configure before start, including when using a custom connected socket factory. */
    public function configurePq(?string $mode,?string $serverKey=null,?MlKem512 $kem=null):void
    {
        if($this->started)throw new \LogicException('Noise session has already started');
        NoisePq::validateMode($mode);
        if($serverKey!==null)Crypto::length($serverKey,MlKem512::PUBLIC_BYTES);
        $this->pqMode=$mode;$this->serverStaticPqKey=$serverKey;$this->kem=$kem;
    }
    public function isAlive():bool { return !$this->closed&&$this->channel!==null&&$this->socket->isConnected(); }
    private function establish(NoiseHandshake $handshake):void
    {
        if($this->closed||!$this->socket->isConnected())throw new \RuntimeException('WebSocket connection ended during Noise handshake');
        $this->channel=$handshake->finish();
    }

    /** Returns the authenticated raw 32-byte server static public key. */
    public function start(string $staticPrivate, string $staticPublic, string $clientPayload): string
    {
        if ($this->started) throw new \LogicException('Noise session has already started');
        $this->started = true;
        try {
            Crypto::length($staticPrivate, 32);
            Crypto::length($staticPublic, 32);
            if (!hash_equals(sodium_crypto_scalarmult_base($staticPrivate), $staticPublic)) throw new \InvalidArgumentException('Noise static key pair does not match');
            $pq=$this->pqMode!==null;
            $kem=$pq?($this->kem??OpenSslMlKem512::available()):null;
            if($pq&&$kem===null)throw new \RuntimeException('PQ Noise requires ML-KEM-512 through FFI/OpenSSL 3.5+');
            $resume=$this->serverStaticKey!==null&&(!$pq||$this->serverStaticPqKey!==null);
            $ephemeral = Crypto::x25519KeyPair();
            $handshake = new NoiseHandshake($pq?($resume?NoisePq::IK:NoisePq::XX):($resume?NoiseHandshake::IK:NoiseHandshake::XX));
            if ($resume) $handshake->authenticate($this->serverStaticKey);
            $handshake->authenticate($ephemeral['public']);
            $helloFields = [1 => $ephemeral['public']];
            $clientKem=null;
            if($pq)$helloFields[9]=$resume?6:2;
            if($resume){
                if($kem!==null){
                    $enc=$kem->encapsulate($this->serverStaticPqKey);
                    Crypto::length($enc['secret'],32);
                    $handshake->authenticate($enc['ciphertext']);$handshake->mixKey($enc['secret']);
                    $clientKem=$kem->keyPair();$extended=NoisePq::clientEphemeral($clientKem['public']);
                    $handshake->authenticate($extended['hash']);
                    $handshake->mixKey(Crypto::x25519($ephemeral['private'],$this->serverStaticKey));
                    $helloFields[3]=$handshake->encrypt($staticPublic.$clientPayload);
                    $handshake->mixKey(Crypto::x25519($staticPrivate,$this->serverStaticKey));
                    $helloFields[5]=NoisePq::clientCiphertext($enc['ciphertext']);$helloFields[10]=$extended['tlv'];
                }else{
                    $handshake->mixKey(Crypto::x25519($ephemeral['private'],$this->serverStaticKey));
                    $helloFields[2]=$handshake->encrypt($staticPublic);
                    $handshake->mixKey(Crypto::x25519($staticPrivate,$this->serverStaticKey));
                    $helloFields[3]=$handshake->encrypt($clientPayload);
                }
            }
            $hello = self::message($helloFields);
            $this->socket->send($this->frames->encode(self::message([2 => $hello])));
            $frame = $this->nextFrame($this->handshakeTimeoutSeconds);
            if ($frame === null) throw new \RuntimeException('Noise server hello timed out');
            $server = self::fields(self::required(self::fields($frame), 3));
            $serverEphemeral = self::required($server, 1);
            Crypto::length($serverEphemeral, 32);
            if ($resume && !isset($server[2])) {
                $handshake->authenticate($serverEphemeral);
                if($kem!==null&&$clientKem!==null){
                    $ciphertext=NoisePq::serverCiphertext(self::required($server,6));
                    $secret=$kem->decapsulate($clientKem['private'],$ciphertext);Crypto::length($secret,32);
                    $handshake->authenticate($ciphertext);$handshake->mixKey($secret);
                }
                $handshake->mixKey(Crypto::x25519($ephemeral['private'],$serverEphemeral));
                $handshake->mixKey(Crypto::x25519($staticPrivate,$serverEphemeral));
                // The persisted static key was authenticated by the previous XX
                // certificate chain. Its DH possession authenticates this resume.
                $handshake->decrypt(self::required($server,3));
                $this->establish($handshake);
                return $this->serverStaticKey;
            }
            if ($resume) {
                $handshake = new NoiseHandshake($pq?NoisePq::FALLBACK:NoiseHandshake::XX_FALLBACK);
                $handshake->authenticate($ephemeral['public']);
            }
            $handshake->authenticate($serverEphemeral);
            $handshake->mixKey(Crypto::x25519($ephemeral['private'], $serverEphemeral));
            $serverStatic = $handshake->decrypt(self::required($server, 2));
            Crypto::length($serverStatic, 32);
            $handshake->mixKey(Crypto::x25519($ephemeral['private'], $serverStatic));
            $certificate = $handshake->decrypt(self::required($server, 3));
            $pqHello=$kem===null?null:NoisePq::serverHello($certificate);
            NoiseCertificate::verify($pqHello['certificate']??$certificate, $serverStatic, $this->rootPublicKey, $this->rootSerial);
            $pqCiphertext=null;
            if($kem!==null&&$pqHello!==null){
                $enc=$kem->encapsulate($pqHello['public']);Crypto::length($enc['ciphertext'],768);Crypto::length($enc['secret'],32);
                $pqCiphertext=$enc['ciphertext'];$handshake->authenticate($pqCiphertext);$handshake->mixKey($enc['secret']);
            }
            $encryptedStatic = $handshake->encrypt($staticPublic);
            $handshake->mixKey(Crypto::x25519($staticPrivate, $serverEphemeral));
            $encryptedPayload = $handshake->encrypt($clientPayload);
            $finishFields=[1=>$encryptedStatic,2=>$encryptedPayload];
            if($pqCiphertext!==null)$finishFields[3]=$pqCiphertext;
            $finish = self::message($finishFields);
            $this->socket->send($this->frames->encode(self::message([4 => $finish])));
            $this->establish($handshake);
            return $serverStatic;
        } catch (\Throwable $error) { $this->close(); throw $error; }
    }

    public function sendNode(BinaryNode $node): void
    {
        if ($this->channel === null) throw new \LogicException('Noise session is not established');
        try { $this->socket->send($this->frames->encode($this->channel->encrypt($this->binary->encode($node, true)))); }
        catch (\Throwable $error) { $this->close(); throw $error; }
    }

    public function receiveNode(float $timeoutSeconds = 1.0): ?BinaryNode
    {
        if ($this->channel === null) throw new \LogicException('Noise session is not established');
        try {
            $frame = $this->nextFrame($timeoutSeconds);
            return $frame === null ? null : $this->binary->decode($this->channel->decrypt($frame), true);
        } catch (\Throwable $error) { $this->close(); throw $error; }
    }

    public function close(): void
    {
        $this->closed = true;
        $this->channel = null;
        $this->inbox = [];
        $this->socket->close();
    }

    private function nextFrame(float $timeoutSeconds): ?string
    {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds < 0) throw new \InvalidArgumentException('Invalid Noise receive timeout');
        $deadline = microtime(true) + $timeoutSeconds;
        do {
            if ($this->inbox !== []) return array_shift($this->inbox);
            $chunk = $this->socket->receive(max(0.0, $deadline - microtime(true)));
            if ($chunk === null) return null;
            foreach ($this->frames->push($chunk) as $frame) $this->inbox[] = $frame;
        } while ($this->inbox !== [] || microtime(true) < $deadline);
        return null;
    }

    /** @param array<int,int|string> $fields */
    private static function message(array $fields): string
    {
        $out = [];
        foreach ($fields as $number => $value) $out[] = ['number' => $number, 'wire' => is_int($value)?0:2, 'value' => $value];
        return Protobuf::encode($out);
    }

    /** @return array<int,string> */
    private static function fields(string $message): array
    {
        $out = [];
        foreach (Protobuf::decode($message, 1048576, 64) as $field) {
            if ($field['wire'] !== 2) continue;
            if (isset($out[$field['number']])) throw new \UnexpectedValueException('Duplicate Noise handshake field');
            if (!is_string($field['value'])) throw new \UnexpectedValueException('Invalid Noise handshake bytes');
            $out[$field['number']] = $field['value'];
        }
        return $out;
    }

    /** @param array<int,string> $fields */
    private static function required(array $fields, int $number): string
    {
        return $fields[$number] ?? throw new \UnexpectedValueException('Missing Noise handshake field ' . $number);
    }
}
