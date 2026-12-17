<?php

declare(strict_types=1);

namespace ScanAndPay\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ScanAndPay\Exceptions\ApiException;
use ScanAndPay\Exceptions\NetworkException;
use ScanAndPay\HttpClient;
use ScanAndPay\Resources\WebhooksResource;
use ScanAndPay\ScanAndPay;
use ScanAndPay\WebhookVerifier;

final class HttpClientSecretTest extends TestCase
{
    public function testNetworkErrorTraceDoesNotHoldTheKey(): void
    {
        $key = 'sp_api_net_KEY_9f3c';
        $sessionId = 'SP_SESS_trace_fixture';
        $baseUrl = 'http://127.0.0.1:1';
        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $http = new HttpClient(
                apiSecret: $key,
                baseUrl: $baseUrl,
                timeoutSeconds: 2,
                retries: 0,
            );
            $client = new ScanAndPay('merchant_test', $key, http: $http);
            $client->getStatus($sessionId);
            $this->fail('Expected a network error');
        } catch (NetworkException $error) {
            $this->assertTraceOmits($error, $key);
            $this->assertTraceOmits($error, $sessionId);
            $this->assertTraceOmits($error, $baseUrl . '/getPaymentStatus');
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testRedirectAnswersWithFixedTextAndDropsTheBody(): void
    {
        $key = 'sp_api_redirect_KEY_9f3c';
        $countFile = tempnam(sys_get_temp_dir(), 'sap-count');
        $script = tempnam(sys_get_temp_dir(), 'sap-redirect');
        if ($countFile === false || $script === false) {
            $this->fail('Could not create temporary files');
        }
        file_put_contents($script, $this->redirectServer());
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script, $key . $key, $countFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->fail('Could not start the redirect server');
        }

        try {
            $address = fgets($pipes[1]);
            $this->assertIsString($address);
            $address = trim($address);
            $this->assertNotSame('', $address);

            $http = new HttpClient(
                apiSecret: $key,
                baseUrl: 'http://' . $address,
                timeoutSeconds: 2,
                retries: 2,
                baseMs: 50,
            );

            $saved = ini_get('zend.exception_ignore_args');
            ini_set('zend.exception_ignore_args', '0');
            try {
                $http->get('/getPaymentStatus');
                $this->fail('Expected a redirect error');
            } catch (ApiException $error) {
                $this->assertSame('0', ini_get('zend.exception_ignore_args'));
                $this->assertSame(
                    'The API address answered with a redirect. Check your API base URL.',
                    $error->getMessage()
                );
                $this->assertSame(307, $error->statusCode);
                $this->assertSame([], $error->responseBody);
                $this->assertStringNotContainsString($key, $error->getMessage());
                $this->assertTraceOmits($error, $key);
            } finally {
                if ($saved !== false) {
                    ini_set('zend.exception_ignore_args', $saved);
                }
            }
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $hits = is_file($countFile) ? (int) file_get_contents($countFile) : -1;
            @unlink($countFile);
            @unlink($script);
        }

        $this->assertSame(1, $hits);
    }

    public function testConstructorTraceOmitsSecrets(): void
    {
        $key = 'sp_api_ctor_KEY_9f3c';
        $notice = 'whsec_notice_KEY_9f3c';
        $previousNotice = 'whsec_previous_KEY_9f3c';
        $saved = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            try {
                new ScanAndPay(
                    merchantId: '',
                    apiSecret: $key,
                    webhookSecret: $notice,
                    previousWebhookSecret: $previousNotice,
                );
                $this->fail('Expected empty merchantId to throw');
            } catch (\InvalidArgumentException $error) {
                $this->assertSame('merchantId must not be empty', $error->getMessage());
                $this->assertTraceOmits($error, $key);
                $this->assertTraceOmits($error, $notice);
                $this->assertTraceOmits($error, $previousNotice);
            }

            try {
                new ScanAndPay(
                    merchantId: 'merchant_test',
                    apiSecret: $key,
                    webhookSecret: $notice,
                    baseUrl: 'not-a-url',
                    previousWebhookSecret: $previousNotice,
                );
                $this->fail('Expected invalid baseUrl to throw');
            } catch (\InvalidArgumentException $error) {
                $this->assertSame('baseUrl must be a valid URL', $error->getMessage());
                $this->assertTraceOmits($error, $key);
                $this->assertTraceOmits($error, $notice);
                $this->assertTraceOmits($error, $previousNotice);
            }
        } finally {
            if ($saved !== false) {
                ini_set('zend.exception_ignore_args', $saved);
            }
        }
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testNonStringApiKeysFailAfterTraceArgumentsAreRedacted(bool $useSdk): void
    {
        $notice = 'whsec_current_invalid_key_fixture';
        $previous = 'whsec_previous_invalid_key_fixture';
        $address = 'https://api.example.com/private-path';

        $this->withTraceArguments(function () use ($useSdk, $notice, $previous, $address): void {
            foreach ([null, 42, [$notice]] as $key) {
                try {
                    if ($useSdk) {
                        new ScanAndPay('merchant_test', $key, $notice, baseUrl: $address, previousWebhookSecret: $previous);
                    } else {
                        new HttpClient($key, $address);
                    }
                    $this->fail('Expected an invalid API key to throw');
                } catch (\TypeError $error) {
                    $this->assertSame('apiSecret must be a string', $error->getMessage());
                    $this->assertTraceOmits($error, $notice);
                    $this->assertTraceOmits($error, $previous);
                    $this->assertTraceOmits($error, $address);
                }
            }
        });
    }

    #[TestWith([ScanAndPay::class, 'baseUrl', 'https://api.example.com'])]
    #[TestWith([ScanAndPay::class, 'apiSecret', 'sp_api_test'])]
    #[TestWith([HttpClient::class, 'baseUrl', 'https://api.example.com'])]
    #[TestWith([HttpClient::class, 'apiSecret', 'sp_api_test'])]
    public function testStringableConstructorArgumentsAreRejected(string $class, string $parameter, string $value): void
    {
        $arguments = ['apiSecret' => 'sp_api_test', 'baseUrl' => 'https://api.example.com'];
        if ($class === ScanAndPay::class) {
            $arguments['merchantId'] = 'merchant_test';
        }
        $stringable = new class ($value) implements \Stringable {
            public function __construct(private readonly string $value) {}

            public function __toString(): string
            {
                return $this->value;
            }
        };
        $arguments[$parameter] = $stringable;

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessageMatches('/^' . $parameter . ' must be a string$/');
        // Reflection invokes the constructor with PHP's weak argument coercion.
        (new \ReflectionClass($class))->newInstanceArgs($arguments);
    }

    public function testTypeErrorsOmitSensitiveArguments(): void
    {
        $key = 'sp_api_type_error_fixture';
        $notice = 'whsec_type_error_fixture';
        $previous = 'whsec_previous_type_error_fixture';
        $address = 'https://api.example.com/private-path';
        $id = 'SP_SESS_refund_type_error_fixture';
        $reason = 'refund_reason_type_error_fixture';
        $client = new ScanAndPay('merchant_test', $key);

        $calls = [
            'merchantId' => static fn () => new ScanAndPay(null, $key, $notice, previousWebhookSecret: $previous),
            'http' => static fn () => new ScanAndPay('merchant_test', $key, $notice, $address),
            'nonceStore' => static fn () => new WebhookVerifier($notice, $previous),
            'timeoutSeconds' => static fn () => new HttpClient($key, $address, 'invalid'),
            'amountCents' => static fn () => $client->createRefund($id, 'invalid', $reason),
        ];

        $this->withTraceArguments(function () use ($calls, $key, $notice, $previous, $address, $id, $reason): void {
            foreach ($calls as $parameter => $call) {
                try {
                    $call();
                    $this->fail('Expected a TypeError for ' . $parameter);
                } catch (\TypeError $error) {
                    $this->assertStringContainsString('($' . $parameter . ')', $error->getMessage());
                    foreach ([$key, $notice, $previous, $address, $id, $reason] as $value) {
                        $this->assertTraceOmits($error, $value);
                    }
                }
            }
        });
    }

    #[TestWith([WebhookVerifier::class])]
    #[TestWith([WebhooksResource::class])]
    public function testWebhookConstructorTracesOmitPreviousSecret(string $class): void
    {
        $previous = 'whsec_previous_empty_current_fixture';
        $this->withTraceArguments(function () use ($class, $previous): void {
            try {
                new $class('', previousWebhookSecret: $previous);
                $this->fail('Expected an empty webhook secret to throw');
            } catch (\InvalidArgumentException $error) {
                $this->assertSame('webhookSecret must not be empty', $error->getMessage());
                $this->assertTraceOmits($error, $previous);
            }
        });
    }

    public function testRefundNetworkErrorTraceOmitsRequestBody(): void
    {
        $client = new ScanAndPay('merchant_test', 'sp_api_test', http: new HttpClient(
            'sp_api_test', 'http://127.0.0.1:1', timeoutSeconds: 2, retries: 0
        ));
        $id = 'SP_SESS_refund_trace_fixture';
        $reason = 'refund_reason_trace_fixture';

        $this->withTraceArguments(function () use ($client, $id, $reason): void {
            try {
                $client->createRefund($id, 100, $reason);
                $this->fail('Expected a network error');
            } catch (NetworkException $error) {
                $this->assertTraceOmits($error, $id);
                $this->assertTraceOmits($error, $reason);
            }
        });
    }

    public function testRefundEncodingErrorTraceOmitsRequestBody(): void
    {
        $client = new ScanAndPay('merchant_test', 'sp_api_test');
        $id = 'SP_SESS_refund_encoding_fixture';
        $reason = "refund_encoding_fixture\xff";

        $this->withTraceArguments(function () use ($client, $id, $reason): void {
            try {
                $client->createRefund($id, 100, $reason);
                $this->fail('Expected a JSON encoding error');
            } catch (\JsonException $error) {
                $this->assertSame(JSON_ERROR_UTF8, $error->getCode());
                $this->assertTraceOmits($error, $id);
                $this->assertTraceOmits($error, $reason);
            }
        });
    }

    public function testHttpBaseUrlIsOnlyAcceptedForLoopback(): void
    {
        foreach (['http://127.0.0.1', 'http://127.0.0.0', 'http://127.255.255.255:9000', 'https://api.scanandpay.com.au'] as $address) {
            new HttpClient('sp_api_test', $address);
        }

        foreach (['http://api.scanandpay.com.au', 'http://128.0.0.1', 'http://127.0.0.256',
            'http://127.1', 'http://127.0.0.1.example.com', 'ftp://127.20.30.40'] as $address) {
            try {
                new HttpClient('sp_api_test', $address);
                $this->fail('Expected an address outside the HTTP exception to throw');
            } catch (\InvalidArgumentException $error) {
                $this->assertSame('baseUrl must be a full https address', $error->getMessage());
            }
        }
    }

    public function testRejectsCredentialsInBaseUrl(): void
    {
        foreach (['user:pass', 'user', ':pass'] as $userinfo) {
            try {
                new HttpClient('sp_api_test', 'https://' . $userinfo . '@api.example.com');
                $this->fail('Expected a base URL with credentials to throw');
            } catch (\InvalidArgumentException $error) {
                $this->assertSame('baseUrl must be a valid URL', $error->getMessage());
            }
        }
    }

    public function testTrimsApiSecretAndSendsItTrimmed(): void
    {
        $headerFile = tempnam(sys_get_temp_dir(), 'sap-header');
        $script = tempnam(sys_get_temp_dir(), 'sap-echo');
        if ($headerFile === false || $script === false) {
            $this->fail('Could not create temporary files');
        }
        file_put_contents($script, $this->captureKeyServer());
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script, $headerFile],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->fail('Could not start capture server');
        }

        try {
            $address = fgets($pipes[1]);
            $this->assertIsString($address);
            $address = trim($address);
            $this->assertNotSame('', $address);

            $http = new HttpClient(
                apiSecret: "  sp_api_trimmed_key\r\n",
                baseUrl: 'http://' . $address,
                timeoutSeconds: 2,
                retries: 0,
            );
            $this->assertSame(['success' => true], $http->get('/ping'));

            $client = new ScanAndPay(
                merchantId: 'merchant_test',
                apiSecret: "  sp_api_trimmed_key\r\n",
                baseUrl: 'http://' . $address,
            );
            $this->assertTrue($client->ping());
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $captured = is_file($headerFile) ? (string) file_get_contents($headerFile) : '';
            @unlink($headerFile);
            @unlink($script);
        }

        $this->assertSame(2, substr_count($captured, "X-Scanpay-Key: sp_api_trimmed_key\r\n"));
    }

    public function testRejectsApiSecretWithInternalWhitespaceAndOmitsItFromErrorAndTrace(): void
    {
        $saved = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $badSecrets = [
                'sp_api space_secret',
                "sp_api\nnewline_secret",
                "sp_api\r\ncrlf_secret",
                "sp_api\ttab_secret",
            ];
            foreach ($badSecrets as $badSecret) {
                foreach ([
                    fn () => new HttpClient($badSecret, 'https://api.scanandpay.com.au'),
                    fn () => new ScanAndPay('merchant_test', $badSecret),
                ] as $create) {
                    try {
                        $create();
                        $this->fail('Expected InvalidArgumentException for secret with whitespace');
                    } catch (\InvalidArgumentException $error) {
                        $this->assertSame('apiSecret must not contain spaces or line breaks', $error->getMessage());
                        $this->assertStringNotContainsString($badSecret, $error->getMessage());
                        $this->assertTraceOmits($error, $badSecret);
                    }
                }
            }

            foreach ([
                fn () => new HttpClient("  \r\n ", 'https://api.scanandpay.com.au'),
                fn () => new ScanAndPay('merchant_test', "  \r\n "),
            ] as $create) {
                try {
                    $create();
                    $this->fail('Expected InvalidArgumentException for whitespace-only secret');
                } catch (\InvalidArgumentException $error) {
                    $this->assertSame('apiSecret must not be empty', $error->getMessage());
                }
            }
        } finally {
            if ($saved !== false) {
                ini_set('zend.exception_ignore_args', $saved);
            }
        }
    }

    private function captureKeyServer(): string
    {
        return <<<'PHP'
<?php
$socket = stream_socket_server('tcp://127.0.0.1:0');
if ($socket === false) {
    exit(1);
}
fwrite(STDOUT, stream_socket_get_name($socket, false) . "\n");
fflush(STDOUT);
$headerFile = $argv[1];
$captured = '';
for ($i = 0; $i < 2; $i++) {
    $conn = @stream_socket_accept($socket, 5);
    if (!$conn) {
        break;
    }
    $raw = '';
    while (!str_contains($raw, "\r\n\r\n")) {
        $chunk = fread($conn, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    $captured .= $raw;
    $body = '{"success":true}';
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($conn);
}
file_put_contents($headerFile, $captured);
PHP;
    }

    private function withTraceArguments(callable $test): void
    {
        $saved = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $this->assertSame('0', ini_get('zend.exception_ignore_args'));
            $test();
        } finally {
            if ($saved !== false) {
                ini_set('zend.exception_ignore_args', $saved);
            }
        }
    }

    private function assertTraceOmits(\Throwable $error, string $key): void
    {
        $sawArguments = false;
        $pending = [$error];
        while ($pending !== []) {
            $current = array_pop($pending);
            $this->assertStringNotContainsString($key, $current->getMessage());
            foreach ($current->getTrace() as $frame) {
                $class = $frame['class'] ?? '';
                $args = $frame['args'] ?? null;
                if (is_array($args) && $args !== []
                    && str_starts_with($class, 'ScanAndPay\\')
                    && !str_starts_with($class, __NAMESPACE__ . '\\')
                ) {
                    $sawArguments = true;
                }
                $this->assertFalse($this->valueContains($args, $key));
            }
            $previous = $current->getPrevious();
            if ($previous instanceof \Throwable) {
                $pending[] = $previous;
            }
        }
        $this->assertTrue($sawArguments);
    }

    private function valueContains(mixed $value, string $key): bool
    {
        if (is_string($value)) {
            return str_contains($value, $key);
        }
        if (!is_array($value)) {
            return false;
        }
        foreach ($value as $item) {
            if ($this->valueContains($item, $key)) {
                return true;
            }
        }
        return false;
    }

    private function redirectServer(): string
    {
        return <<<'PHP'
<?php
$socket = stream_socket_server('tcp://127.0.0.1:0');
if ($socket === false) {
    fwrite(STDERR, "listen failed\n");
    exit(1);
}
fwrite(STDOUT, stream_socket_get_name($socket, false) . "\n");
fflush(STDOUT);
$body = $argv[1];
$countFile = $argv[2];
$hits = 0;
$first = null;
$deadline = microtime(true) + 5;
stream_set_blocking($socket, false);
while (microtime(true) < $deadline) {
    $conn = @stream_socket_accept($socket, 0);
    if (!$conn) {
        if ($first !== null && (microtime(true) - $first) > 0.8) {
            break;
        }
        usleep(20000);
        continue;
    }
    $hits++;
    if ($first === null) {
        $first = microtime(true);
    }
    stream_set_blocking($conn, true);
    stream_set_timeout($conn, 1);
    $raw = '';
    while (!str_contains($raw, "\r\n\r\n")) {
        $chunk = fread($conn, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
        if (strlen($raw) > 65536) {
            break;
        }
    }
    $head = "HTTP/1.1 307 Temporary Redirect\r\n"
        . "Location: http://127.0.0.1/second-address\r\n"
        . 'Content-Length: ' . (strlen($body) + 100) . "\r\n"
        . "Connection: close\r\n\r\n";
    fwrite($conn, $head . $body);
    fclose($conn);
}
file_put_contents($countFile, (string) $hits);
PHP;
    }
}
