<?php

declare(strict_types=1);

namespace GFeature\Tests;

use GFeature\NativeHttpTransport;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class NativeHttpTransportTest extends TestCase
{
    /** @var list<resource> */
    private array $serverPipes = [];

    /** @var resource|null */
    private mixed $serverProcess = null;

    public function testRequestRejectsHeaderInjectionBeforeOpeningTheConnection(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP header contains a newline');
        (new NativeHttpTransport())->request(
            'GET',
            'http://127.0.0.1:1',
            ['If-None-Match' => "snapshot\r\nX-Injected: true"],
            null,
            10,
            1_024,
        );
    }

    public function testBoundedReadRejectsANonBlockingStreamThatMakesNoProgress(): void
    {
        $streams = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($streams);
        stream_set_blocking($streams[0], false);

        try {
            $method = new ReflectionMethod(NativeHttpTransport::class, 'readBounded');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('made no progress');
            $method->invoke(new NativeHttpTransport(), $streams[0], 8);
        } finally {
            fclose($streams[0]);
            fclose($streams[1]);
        }
    }

    public function testSseUsesConfiguredTimeoutForTheHandshake(): void
    {
        $url = $this->startServer(400_000, 0);
        $stream = null;
        $error = null;

        try {
            $stream = (new NativeHttpTransport())->openStream($url, [], 50);
        } catch (RuntimeException $caught) {
            $error = $caught;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $this->stopServer();
        }

        self::assertNotNull($error);
    }

    public function testSseExtendsReadTimeoutAfterTheHandshake(): void
    {
        $url = $this->startServer(0, 200_000);
        $stream = null;

        try {
            $stream = (new NativeHttpTransport())->openStream($url, [], 50);
            self::assertSame("data: ready\n", fgets($stream));
            self::assertFalse(stream_get_meta_data($stream)['timed_out']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            $this->stopServer();
        }
    }

    private function startServer(int $headerDelayUs, int $bodyDelayUs): string
    {
        $script = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    exit(2);
}
fwrite(STDOUT, stream_socket_get_name($server, false) . PHP_EOL);
fflush(STDOUT);
$client = stream_socket_accept($server, 5);
if ($client === false) {
    exit(3);
}
$request = '';
while (!str_contains($request, "\r\n\r\n")) {
    $chunk = fread($client, 8192);
    if ($chunk === false || $chunk === '') {
        exit(4);
    }
    $request .= $chunk;
}
usleep((int) $argv[1]);
@fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nConnection: close\r\n\r\n");
@fflush($client);
usleep((int) $argv[2]);
@fwrite($client, "data: ready\n\n");
@fclose($client);
fclose($server);
PHP;
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-r', $script, (string) $headerDelayUs, (string) $bodyDelayUs],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $address = trim((string) fgets($pipes[1]));
        self::assertNotSame('', $address);
        $this->serverProcess = $process;
        $this->serverPipes = [$pipes[1], $pipes[2]];

        return "http://{$address}/events";
    }

    private function stopServer(): void
    {
        if (is_resource($this->serverProcess)) {
            $status = proc_get_status($this->serverProcess);
            if ($status['running']) {
                proc_terminate($this->serverProcess);
            }
        }
        foreach ($this->serverPipes as $pipe) {
            fclose($pipe);
        }
        if (is_resource($this->serverProcess)) {
            proc_close($this->serverProcess);
        }
        $this->serverProcess = null;
        $this->serverPipes = [];
    }
}
