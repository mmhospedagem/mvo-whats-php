<?php
declare(strict_types=1);
namespace MVO\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use MVO\Transport\WebSocket;

final class WebSocketTest extends TestCase
{
    /** @var resource|null */
    private $process = null;
    /** @var array<int,resource> */
    private array $pipes = [];
    private ?WebSocket $socket = null;

    private function peer(string $mode): WebSocket
    {
        $command = [PHP_BINARY];
        if (php_ini_loaded_file() !== false) array_push($command, '-c', php_ini_loaded_file());
        array_push($command, __DIR__ . '/../fixtures/websocket-server.php', $mode);
        $this->process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
        self::assertIsResource($this->process);
        stream_set_timeout($this->pipes[1], 6);
        $address = trim((string) fgets($this->pipes[1]));
        self::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/D', $address);
        if (str_starts_with($mode,'proxy-')) return $this->socket=new WebSocket('ws://peer.invalid/ws/chat',2.0,proxy:($mode==='proxy-http' ? 'http' : 'socks5h').'://test:pass@'.$address);
        return $this->socket = new WebSocket('ws://' . $address . '/ws/chat', $mode==='write-stall'?0.25:2.0);
    }

    protected function tearDown(): void
    {
        $this->socket?->close();
        foreach ($this->pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
        if (is_resource($this->process)) { proc_terminate($this->process); proc_close($this->process); }
    }

    public function testUpgradeMaskingFragmentsAndPingPongAgainstNativePeer(): void
    {
        $socket = $this->peer('valid');
        $socket->connect();
        self::assertTrue($socket->isConnected());
        $socket->send('test payload');
        self::assertSame('hello', $socket->receive(2));
        $result = json_decode((string) fgets($this->pipes[1]), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['opcode' => 2, 'masked' => true, 'payload' => 'test payload'], $result['message']);
        self::assertSame(['opcode' => 10, 'masked' => true, 'payload' => 'p'], $result['pong']);
    }
    /** @return iterable<string,array{string}> */
    public static function proxies():iterable { yield 'HTTP CONNECT'=>['proxy-http']; yield 'SOCKS domain/auth'=>['proxy-socks']; }
    #[DataProvider('proxies')]
    public function testAuthenticatedProxyTunnelBeforeWebSocketUpgrade(string $mode):void {
        $socket=$this->peer($mode); $socket->connect(); $socket->send('through-proxy');
        self::assertSame('hello',$socket->receive(2));
        $result=json_decode((string)fgets($this->pipes[1]),true,32,JSON_THROW_ON_ERROR);
        self::assertSame('through-proxy',$result['message']['payload']); self::assertTrue($result['message']['masked']);
    }

    public function testExtendedMessageLengthsInBothDirections(): void
    {
        $socket = $this->peer('large');
        $socket->connect();
        $socket->send(str_repeat('x', 70000));
        self::assertSame(str_repeat('r', 70000), $socket->receive(2));
        $result = json_decode((string) fgets($this->pipes[1]), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(['length' => 70000, 'masked' => true], $result);
    }

    public function testNonReadingPeerCannotHoldAWriteBeyondItsDeadline():void
    {
        $socket=$this->peer('write-stall');$socket->connect();$started=microtime(true);
        $failure=null;try{for($i=0;$i<64;++$i)$socket->send(str_repeat('w',16000000));}catch(\RuntimeException $error){$failure=$error;}
        self::assertNotNull($failure,'Non-reading peer must eventually exhaust the socket buffer');self::assertStringContainsString('timed out',$failure->getMessage());self::assertFalse($socket->isConnected());self::assertLessThan(3.0,microtime(true)-$started);
    }
    public function testPeerEofDuringUpgradeLeavesNoConnectedSocket():void
    {
        $socket=$this->peer('upgrade-eof');try{$socket->connect();self::fail('Incomplete upgrade accepted');}catch(\RuntimeException){self::assertFalse($socket->isConnected());}$socket->close();$socket->close();self::assertFalse($socket->isConnected());
    }

    public function testIdleTimeoutKeepsConnectionOpen(): void
    {
        $socket = $this->peer('idle');
        $socket->connect();
        self::assertNull($socket->receive(0.01));
        self::assertTrue($socket->isConnected());
    }

    public function testHandledSignalInterruptsReadWithoutDisconnecting():void
    {
        if(!function_exists('pcntl_alarm')||!function_exists('pcntl_signal_get_handler'))self::markTestSkipped('POSIX signals are unavailable');
        $socket=$this->peer('idle');$socket->connect();$interrupted=false;
        $async=pcntl_async_signals(true);$previous=pcntl_signal_get_handler(SIGALRM);
        pcntl_signal(SIGALRM,static function()use(&$interrupted):void{$interrupted=true;});
        try{
            pcntl_alarm(1);$start=microtime(true);
            self::assertNull($socket->receive(3));
            self::assertTrue($interrupted);self::assertLessThan(2.5,microtime(true)-$start);
            self::assertTrue($socket->isConnected());self::assertNull($socket->receive(0.01));
        }finally{pcntl_alarm(0);pcntl_signal(SIGALRM,$previous);pcntl_async_signals($async);}
    }

    /** @return iterable<string,array{string}> */
    public static function invalidUpgrade(): iterable
    {
        yield 'invalid accept' => ['bad-accept'];
        yield 'unnegotiated extension' => ['bad-extension'];
    }

    #[DataProvider('invalidUpgrade')]
    public function testRejectsInvalidUpgrade(string $mode): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->peer($mode)->connect();
    }

    /** @return iterable<string,array{string,class-string<\Throwable>}> */
    public static function invalidFrame(): iterable
    {
        yield 'masked server frame' => ['masked-frame', \UnexpectedValueException::class];
        yield 'reserved opcode' => ['bad-opcode', \UnexpectedValueException::class];
        yield 'fragmented control' => ['bad-control', \UnexpectedValueException::class];
        yield 'noncanonical length' => ['noncanonical', \UnexpectedValueException::class];
        yield 'oversized length' => ['oversized', \LengthException::class];
        yield 'server closes' => ['close', \RuntimeException::class];
    }

    #[DataProvider('invalidFrame')]
    public function testProtocolFailuresCloseConnection(string $mode, string $exception): void
    {
        $socket = $this->peer($mode);
        $socket->connect();
        try { $socket->receive(2); self::fail('Expected protocol failure'); }
        catch (\Throwable $error) { self::assertInstanceOf($exception, $error); }
        self::assertFalse($socket->isConnected());
    }

    public function testRejectsCredentialsInUrl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new WebSocket('wss://username@web.whatsapp.com/ws/chat'))->connect();
    }
}
