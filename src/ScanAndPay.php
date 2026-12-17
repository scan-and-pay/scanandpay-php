<?php

declare(strict_types=1);

namespace ScanAndPay;

/**
 * Official Scan & Pay PHP client.
 *
 * Usage:
 *   $client = new ScanAndPay(
 *       merchantId: 'merchant_123',
 *       apiSecret: 'sp_api_live_...'
 *   );
 *
 *   // Create a session — amountCents is an integer number of cents.
 *   $session = $client->sessions->create(
 *       amountCents: 1990, // $19.90
 *       platformOrderId: 'order_456',
 *       merchantName: 'Acme Coffee'
 *   );
 *
 *   // Retrieve status
 *   $status = $client->sessions->retrieve($session->sessionId);
 *
 * See https://docs.scanandpay.com.au/api/payments for the full contract.
 */
final class ScanAndPay
{
    public const DEFAULT_BASE_URL = 'https://api.scanandpay.com.au';

    public readonly Resources\SessionResource $sessions;
    public readonly Resources\RefundResource $refunds;
    private readonly ?Resources\WebhooksResource $webhooks;
    private readonly HttpClient $http;

    public function __construct(
        private readonly string $merchantId,
        #[\SensitiveParameter]
        mixed $apiSecret,
        #[\SensitiveParameter]
        ?string $webhookSecret = null,
        #[\SensitiveParameter]
        ?HttpClient $http = null,
        #[\SensitiveParameter]
        mixed $baseUrl = self::DEFAULT_BASE_URL,
        #[\SensitiveParameter]
        ?string $previousWebhookSecret = null,
    ) {
        if ($merchantId === '') {
            throw new \InvalidArgumentException('merchantId must not be empty');
        }
        if (!is_string($apiSecret)) {
            throw new \TypeError('apiSecret must be a string');
        }
        if (!is_string($baseUrl)) {
            throw new \TypeError('baseUrl must be a string');
        }
        $apiKey = trim($apiSecret, " \t\n\r\v\f");
        if ($apiKey === '') {
            throw new \InvalidArgumentException('apiSecret must not be empty');
        }
        if (preg_match('/\A[\x21-\x7E]+\z/', $apiKey) !== 1) {
            throw new \InvalidArgumentException('apiSecret must not contain spaces or line breaks');
        }

        $this->http = $http ?? new HttpClient($apiKey, $baseUrl);
        $this->sessions = new Resources\SessionResource($this->merchantId, $this->http);
        $this->refunds = new Resources\RefundResource($this->merchantId, $this->http);
        $this->webhooks = $webhookSecret !== null
            ? new Resources\WebhooksResource($webhookSecret, $previousWebhookSecret)
            : null;
    }

    /**
     * Webhook verification resource.
     *
     * @throws \LogicException if webhookSecret was not provided to the constructor.
     */
    public function webhooks(): Resources\WebhooksResource
    {
        if ($this->webhooks === null) {
            throw new \LogicException('webhookSecret is required to use the webhooks resource');
        }
        return $this->webhooks;
    }

    /**
     * @param string|null                $payId    @deprecated Ignored — no merchant PayID is needed.
     * @param array<string, string>|null $metadata Free-form k/v bag echoed in
     *                                             the webhook (50 keys × 500
     *                                             chars max).
     */
    public function createSession(
        int $amountCents,
        string $platformOrderId,
        ?string $payId = null,
        ?string $merchantName = null,
        ?string $reference = null,
        string $source = 'api',
        string $currency = 'AUD',
        ?string $idempotencyKey = null,
        ?array $metadata = null,
    ): PaymentSession {
        return $this->sessions->create(
            amountCents: $amountCents,
            platformOrderId: $platformOrderId,
            payId: $payId,
            merchantName: $merchantName,
            reference: $reference,
            source: $source,
            currency: $currency,
            idempotencyKey: $idempotencyKey,
            metadata: $metadata,
        );
    }

    public function getStatus(#[\SensitiveParameter] string $sessionId): PaymentSession
    {
        return $this->sessions->retrieve($sessionId);
    }

    public function createRefund(
        #[\SensitiveParameter]
        string $paymentSessionId,
        int $amountCents,
        #[\SensitiveParameter]
        ?string $reason = null,
        ?string $idempotencyKey = null,
    ): Refund {
        return $this->refunds->create(
            paymentSessionId: $paymentSessionId,
            amountCents: $amountCents,
            reason: $reason,
            idempotencyKey: $idempotencyKey,
        );
    }

    /**
     * Health check — returns true if the API is reachable.
     */
    public function ping(): bool
    {
        try {
            $response = $this->http->get('/ping');
            return ($response['success'] ?? false) === true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function merchantId(): string
    {
        return $this->merchantId;
    }
}
