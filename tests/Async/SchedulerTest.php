<?php

declare(strict_types=1);

namespace Owner888\Async\Test\Async;

use Closure;
use PHPUnit\Framework\TestCase;
use Owner888\Async\Async;
use Owner888\Async\AsyncError;
use Owner888\Async\Loop;
use Owner888\Async\Scheduler;
use Owner888\Async\Socket;

final class SchedulerTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        Loop::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        Loop::reset();
    }

    public function testNativeSchedulerIsTheNativeLoop(): void
    {
        self::assertSame(Loop::get(), Loop::scheduler());
    }

    public function testHostOwnsSocketWatchersAndFutureCallbacks(): void
    {
        $host = new Loop();
        $scheduler = $this->scheduler($host);
        Loop::useScheduler($scheduler);
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);
        stream_set_blocking($server, false);
        $address = stream_socket_get_name($server, false);
        $listener = null;
        $listener = $host->onReadable($server, function ($stream) use ($host, &$listener): void {
            $connection = stream_socket_accept($stream, 0);
            if ($connection === false) {
                return;
            }
            $host->cancel($listener);
            stream_set_blocking($connection, false);
            $reader = null;
            $buffer = '';
            $reader = $host->onReadable($connection, function ($peer) use ($host, &$reader, &$buffer): void {
                $buffer .= fread($peer, 8192);
                if (!str_contains($buffer, 'PING')) {
                    return;
                }
                $host->cancel($reader);
                $host->delay(0.02, static function () use ($peer): void {
                    fwrite($peer, 'PONG');
                    fclose($peer);
                });
            });
        });
        $watchdog = $host->delay(2.0, static function (): void {
            throw new \RuntimeException('Host scheduler did not complete the socket operation');
        });
        $result = null;
        $error = null;
        $heartbeat = false;
        $future = Async::spawn(static function () use ($address): string {
            [$hostName, $port] = explode(':', $address, 2);
            $socket = Socket::connect($hostName, (int) $port, timeout: 1.0);
            try {
                $socket->write('PING', 1.0);
                return $socket->read(4, 1.0) ?? '';
            } finally {
                $socket->close();
            }
        });
        $host->delay(0.005, static function () use (&$heartbeat): void {
            $heartbeat = true;
        });
        $future->onComplete(static function (?\Throwable $failure, mixed $value) use ($host, $watchdog, &$error, &$result): void {
            $host->cancel($watchdog);
            $error = $failure;
            $result = $value;
        });
        try {
            $host->run();
        } finally {
            fclose($server);
        }

        self::assertNull($error);
        self::assertSame('PONG', $result);
        self::assertTrue($heartbeat);
        self::assertSame($scheduler, Loop::scheduler());
        $this->expectException(AsyncError::class);
        Loop::get();
    }

    public function testStandaloneRunCannotDriveAnExternalScheduler(): void
    {
        Loop::useScheduler($this->scheduler(new Loop()));
        $this->expectException(AsyncError::class);
        Async::run(static fn () => null);
    }

    public function testSelectedSchedulerCannotBeReplaced(): void
    {
        $first = $this->scheduler(new Loop());
        Loop::useScheduler($first);
        Loop::useScheduler($first);
        $this->expectException(AsyncError::class);
        Loop::useScheduler($this->scheduler(new Loop()));
    }

    public function testNativeLoopCannotBeReplacedAfterUse(): void
    {
        Loop::get();
        $this->expectException(AsyncError::class);
        Loop::useScheduler($this->scheduler(new Loop()));
    }

    private function scheduler(Loop $host): Scheduler
    {
        return new class($host) implements Scheduler {
            public function __construct(private readonly Loop $host)
            {
            }

            #[\Override]
            public function defer(Closure $callback): void
            {
                $this->host->defer($callback);
            }

            #[\Override]
            public function delay(float $seconds, Closure $callback): string
            {
                return $this->host->delay($seconds, $callback);
            }

            #[\Override]
            public function repeat(float $seconds, Closure $callback): string
            {
                return $this->host->repeat($seconds, $callback);
            }

            #[\Override]
            public function onReadable($stream, Closure $callback): string
            {
                return $this->host->onReadable($stream, $callback);
            }

            #[\Override]
            public function onWritable($stream, Closure $callback): string
            {
                return $this->host->onWritable($stream, $callback);
            }

            #[\Override]
            public function cancel(string $id): void
            {
                $this->host->cancel($id);
            }
        };
    }
}
