<?php

declare(strict_types=1);

namespace ScanAndPay\Tests;

use PHPUnit\Framework\TestCase;
use ScanAndPay\Exceptions\WebhookSignatureException;
use ScanAndPay\InMemoryNonceStore;
use ScanAndPay\WebhookEvent;
use ScanAndPay\WebhookVerifier;

final class WebhookVerifierTest extends TestCase
{
    private const SECRET = 'test_webhook_secret_with_enough_entropy';
    private const PREVIOUS_SECRET = 'previous_rotation_secret_with_entropy';

    public function testValidSignaturePasses(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = $this->canonicalBody();
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $event = $verifier->verify($signature, $body);

        $this->assertInstanceOf(WebhookEvent::class, $event);
        $this->assertSame('order_456', $event->orderId);
        $this->assertSame('SP_SESS_abc123', $event->paymentSessionId);
        $this->assertSame('confirmed', $event->status);
        $this->assertTrue($event->isPaid());
        $this->assertSame(1990.0, $event->amount);
        $this->assertNull($event->reference);
    }

    public function testReadsTheCustomerReferenceFromTheSignedEvent(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $payload = json_decode($this->canonicalBody(), true, flags: JSON_THROW_ON_ERROR);
        $payload['reference'] = 'P_9JZGH5XK208H-2';
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $event = $verifier->verify(hash_hmac('sha256', $body, self::SECRET), $body);

        $this->assertSame('P_9JZGH5XK208H-2', $event->reference);
        $this->assertSame($payload['tx_id'], $event->txId);
    }

    public function testTamperedBodyFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = $this->canonicalBody();
        $signature = hash_hmac('sha256', $body, self::SECRET);
        $tampered = str_replace('1990', '0001', $body);

        $this->expectException(WebhookSignatureException::class);
        $this->expectExceptionMessage('Invalid signature');
        $verifier->verify($signature, $tampered);
    }

    public function testWrongSecretFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = $this->canonicalBody();
        $signature = hash_hmac('sha256', $body, 'wrong_secret');

        $this->expectException(WebhookSignatureException::class);
        $verifier->verify($signature, $body);
    }

    public function testEmptySignatureFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);

        $this->expectException(WebhookSignatureException::class);
        $verifier->verify('', $this->canonicalBody());
    }

    public function testEmptyBodyFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);

        $this->expectException(WebhookSignatureException::class);
        $verifier->verify(hash_hmac('sha256', '', self::SECRET), '');
    }

    public function testInvalidJsonFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = '{not-json';
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $this->expectException(WebhookSignatureException::class);
        $this->expectExceptionMessage('Invalid JSON payload');
        $verifier->verify($signature, $body);
    }

    public function testMissingRequiredFieldFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = json_encode([
            'order_id' => 'order_456',
        ]);
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $this->expectException(WebhookSignatureException::class);
        $verifier->verify($signature, $body);
    }

    public function testStaleTimestampFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = $this->bodyWithTimestamp(time() - (WebhookVerifier::TIMESTAMP_SKEW_SECONDS + 5));
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $this->expectException(WebhookSignatureException::class);
        $this->expectExceptionMessageMatches('/Timestamp skew/');
        $verifier->verify($signature, $body);
    }

    public function testFutureTimestampFails(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = $this->bodyWithTimestamp(time() + (WebhookVerifier::TIMESTAMP_SKEW_SECONDS + 5));
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $this->expectException(WebhookSignatureException::class);
        $verifier->verify($signature, $body);
    }

    public function testReplayedNonceFails(): void
    {
        $store = new InMemoryNonceStore();
        $verifier = new WebhookVerifier(self::SECRET, $store);
        $body = $this->canonicalBody();
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $verifier->verify($signature, $body);

        $this->expectException(WebhookSignatureException::class);
        $this->expectExceptionMessage('Replayed nonce');
        $verifier->verify($signature, $body);
    }

    public function testDifferentNonceSucceedsAfterFirstDelivery(): void
    {
        $store = new InMemoryNonceStore();
        $verifier = new WebhookVerifier(self::SECRET, $store);

        $body1 = $this->canonicalBody('nonce_one');
        $verifier->verify(hash_hmac('sha256', $body1, self::SECRET), $body1);

        $body2 = $this->canonicalBody('nonce_two');
        $event = $verifier->verify(hash_hmac('sha256', $body2, self::SECRET), $body2);
        $this->assertSame('nonce_two', $event->nonce);
    }

    public function testFailedStatusEvent(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $body = json_encode([
            'order_id' => 'order_456',
            'payment_session_id' => 'SP_SESS_abc123',
            'status' => 'failed',
            'amount' => 1990,
            'currency' => 'AUD',
            'tx_id' => 'SP_SESS_abc123',
            'timestamp' => time(),
            'nonce' => 'unique_failed',
        ]);
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $event = $verifier->verify($signature, $body);
        $this->assertTrue($event->isFailed());
        $this->assertFalse($event->isPaid());
    }

    // ---- rotation-aware verification ---------------------------------------

    public function testAcceptsSignatureFromPreviousSecretDuringRotation(): void
    {
        $verifier = new WebhookVerifier(
            webhookSecret: self::SECRET,
            previousWebhookSecret: self::PREVIOUS_SECRET,
        );
        $body = $this->canonicalBody('rotation_a');
        // Server signed with the previous secret (still in 30d grace window).
        $signature = hash_hmac('sha256', $body, self::PREVIOUS_SECRET);

        $event = $verifier->verify($signature, $body);
        $this->assertSame('rotation_a', $event->nonce);
    }

    public function testStillAcceptsCurrentSecretWithRotationConfigured(): void
    {
        $verifier = new WebhookVerifier(
            webhookSecret: self::SECRET,
            previousWebhookSecret: self::PREVIOUS_SECRET,
        );
        $body = $this->canonicalBody('rotation_b');
        $signature = hash_hmac('sha256', $body, self::SECRET);

        $event = $verifier->verify($signature, $body);
        $this->assertSame('rotation_b', $event->nonce);
    }

    public function testRejectsSignatureFromUnrelatedSecretEvenWithPreviousConfigured(): void
    {
        $verifier = new WebhookVerifier(
            webhookSecret: self::SECRET,
            previousWebhookSecret: self::PREVIOUS_SECRET,
        );
        $body = $this->canonicalBody();
        $signature = hash_hmac('sha256', $body, 'completely_unrelated_secret');

        $this->expectException(WebhookSignatureException::class);
        $this->expectExceptionMessage('Invalid signature');
        $verifier->verify($signature, $body);
    }

    public function testEmptyPreviousSecretIsTreatedAsAbsent(): void
    {
        // Passing an empty string as previousWebhookSecret should disable
        // the fallback path, not enable a wildcard.
        $verifier = new WebhookVerifier(
            webhookSecret: self::SECRET,
            previousWebhookSecret: '',
        );
        $body = $this->canonicalBody();
        $signature = hash_hmac('sha256', $body, '');

        $this->expectException(WebhookSignatureException::class);
        $verifier->verify($signature, $body);
    }

    public function testRejectsTextTimestampAndDoesNotRememberNonce(): void
    {
        $store = new InMemoryNonceStore();
        $verifier = new WebhookVerifier(self::SECRET, $store);
        $payload = json_decode($this->canonicalBody('nonce_text_time'), true, flags: JSON_THROW_ON_ERROR);
        $payload['timestamp'] = (string) time();
        $badBody = json_encode($payload, JSON_THROW_ON_ERROR);

        try {
            $verifier->verify(hash_hmac('sha256', $badBody, self::SECRET), $badBody);
            $this->fail('Expected WebhookSignatureException for text timestamp');
        } catch (WebhookSignatureException $e) {
            $this->assertSame('timestamp must be a whole number', $e->getMessage());
        }

        $goodBody = $this->canonicalBody('nonce_text_time');
        $event = $verifier->verify(hash_hmac('sha256', $goodBody, self::SECRET), $goodBody);
        $this->assertSame('nonce_text_time', $event->nonce);
    }

    public function testRejectsFractionalTimestampAndDoesNotRememberNonce(): void
    {
        $store = new InMemoryNonceStore();
        $verifier = new WebhookVerifier(self::SECRET, $store);
        $payload = json_decode($this->canonicalBody('nonce_frac_time'), true, flags: JSON_THROW_ON_ERROR);
        $payload['timestamp'] = time() + 0.5;
        $badBody = json_encode($payload, JSON_THROW_ON_ERROR);

        try {
            $verifier->verify(hash_hmac('sha256', $badBody, self::SECRET), $badBody);
            $this->fail('Expected WebhookSignatureException for fractional timestamp');
        } catch (WebhookSignatureException $e) {
            $this->assertSame('timestamp must be a whole number', $e->getMessage());
        }

        $goodBody = $this->canonicalBody('nonce_frac_time');
        $event = $verifier->verify(hash_hmac('sha256', $goodBody, self::SECRET), $goodBody);
        $this->assertSame('nonce_frac_time', $event->nonce);
    }

    public function testRejectsMissingTimestampAndDoesNotRememberNonce(): void
    {
        $store = new InMemoryNonceStore();
        $verifier = new WebhookVerifier(self::SECRET, $store);
        $payload = json_decode($this->canonicalBody('nonce_missing_time'), true, flags: JSON_THROW_ON_ERROR);
        unset($payload['timestamp']);
        $badBody = json_encode($payload, JSON_THROW_ON_ERROR);

        try {
            $verifier->verify(hash_hmac('sha256', $badBody, self::SECRET), $badBody);
            $this->fail('Expected WebhookSignatureException for missing timestamp');
        } catch (WebhookSignatureException $e) {
            $this->assertSame('timestamp must be a whole number', $e->getMessage());
        }

        $goodBody = $this->canonicalBody('nonce_missing_time');
        $event = $verifier->verify(hash_hmac('sha256', $goodBody, self::SECRET), $goodBody);
        $this->assertSame('nonce_missing_time', $event->nonce);
    }

    public function testRejectsEmptyNonce(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);
        $payload = json_decode($this->canonicalBody(''), true, flags: JSON_THROW_ON_ERROR);
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->expectException(WebhookSignatureException::class);
        $this->expectExceptionMessage('nonce must be non-empty text');
        $verifier->verify(hash_hmac('sha256', $body, self::SECRET), $body);
    }

    public function testRejectsNumberAsNonceAndDoesNotRememberIt(): void
    {
        $store = new InMemoryNonceStore();
        $verifier = new WebhookVerifier(self::SECRET, $store);
        $payload = json_decode($this->canonicalBody('12345'), true, flags: JSON_THROW_ON_ERROR);
        $payload['nonce'] = 12345;
        $badBody = json_encode($payload, JSON_THROW_ON_ERROR);

        try {
            $verifier->verify(hash_hmac('sha256', $badBody, self::SECRET), $badBody);
            $this->fail('Expected WebhookSignatureException for numeric nonce');
        } catch (WebhookSignatureException $e) {
            $this->assertSame('nonce must be non-empty text', $e->getMessage());
        }

        $goodBody = $this->canonicalBody('12345');
        $event = $verifier->verify(hash_hmac('sha256', $goodBody, self::SECRET), $goodBody);
        $this->assertSame('12345', $event->nonce);
    }

    private function canonicalBody(string $nonce = 'unique_nonce_1'): string
    {
        return $this->bodyWithTimestamp(time(), $nonce);
    }

    private function bodyWithTimestamp(int $timestamp, string $nonce = 'unique_nonce_1'): string
    {
        return json_encode([
            'order_id' => 'order_456',
            'payment_session_id' => 'SP_SESS_abc123',
            'status' => 'confirmed',
            'amount' => 1990,
            'currency' => 'AUD',
            'tx_id' => 'bank_ref_789',
            'timestamp' => $timestamp,
            'nonce' => $nonce,
        ], JSON_UNESCAPED_SLASHES);
    }
}
