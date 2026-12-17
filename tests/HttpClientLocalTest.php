<?php

declare(strict_types=1);

namespace ScanAndPay\Tests;

use PHPUnit\Framework\TestCase;
use ScanAndPay\Exceptions\ApiException;
use ScanAndPay\Exceptions\NetworkException;
use ScanAndPay\HttpClient;

final class HttpClientLocalTest extends TestCase
{
    /** @var list<array{resource, resource}> */
    private array $servers = [];

    /** @return array{string, resource} */
    private function startServer(): array
    {
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/fixtures/http-router.php'],
            [2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($server);
        $log = $pipes[2];
        $this->servers[] = [$server, $log];
        stream_set_blocking($log, false);
        $deadline = microtime(true) + 3;
        $lines = [];
        $address = null;
        while (count($lines) < 20 && microtime(true) < $deadline) {
            $remaining = max(0, $deadline - microtime(true));
            $micros = (int) (($remaining - (int) $remaining) * 1000000);
            $read = [$log];
            $write = null;
            $except = null;
            $ready = stream_select(
                $read,
                $write,
                $except,
                (int) $remaining,
                min(999999, $micros),
            );
            if ($ready === false || $ready === 0) {
                break;
            }
            $line = fgets($log);
            if (!is_string($line) || $line === '') {
                continue;
            }
            $lines[] = $line;
            if (preg_match('~http://127\.0\.0\.1:\d+~', $line, $matches) === 1) {
                $address = $matches[0];
                break;
            }
        }
        if ($address === null) {
            self::fail('PHP server did not report its address: ' . implode('', $lines));
        }
        return [$address, $log];
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as [$server, $log]) {
            proc_terminate($server);
            fclose($log);
            proc_close($server);
        }
    }

    public function testRefusesRedirectsBeforeForwardingTheApiKey(): void
    {
        [$source, $sourceLog] = $this->startServer();
        [$target, $targetLog] = $this->startServer();
        $client = new HttpClient('fixture-key', $source, timeoutSeconds: 1, retries: 0);
        try {
            $client->get('/redirect', ['port' => parse_url($target, PHP_URL_PORT)]);
            self::fail('Expected the redirect response to be refused');
        } catch (ApiException $e) {
            self::assertSame(307, $e->getCode());
        }

        self::assertStringContainsString('redirect source received key', stream_get_contents($sourceLog));
        self::assertStringNotContainsString('redirect target reached', stream_get_contents($targetLog));
    }

    public function testTimesOutEachAttemptAndRetries(): void
    {
        [$source, $log] = $this->startServer();
        $client = new HttpClient('fixture-key', $source, timeoutSeconds: 1, retries: 1, baseMs: 500);
        try {
            $client->get('/slow');
            self::fail('Expected a network timeout');
        } catch (NetworkException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        }

        self::assertSame(2, substr_count(stream_get_contents($log), 'slow attempt received'));
    }

    public function testRequestsCompleteWithoutWarningsOrDeprecations(): void
    {
        [$source] = $this->startServer();
        $client = new HttpClient('fixture-key', $source, timeoutSeconds: 1, retries: 0);
        set_error_handler(static function (int $level, string $message): never {
            throw new \ErrorException($message, 0, $level);
        }, E_WARNING | E_DEPRECATED);

        try {
            self::assertSame(['success' => true], $client->get('/ok'));
        } finally {
            restore_error_handler();
        }
    }
}
