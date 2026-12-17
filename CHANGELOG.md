# Changelog

## [Unreleased]

## [1.2026.3] - 2026-12-18

### Added

- `createSession()`, `getStatus()` and verified webhook notices carry the payment reference the customer sees (`createSession()` and `getStatus()` return an empty string when a payment has none).
- The QR Pass shows the time left while a payment is waiting.

### Changed

- Requires PHP 8.2 or later (PHP 8.1 no longer receives security updates).
- Only touch phones use the smaller QR code.
- `--scanpay-qr-size` sets the QR code size.
- The end of a payment reads "Payment expired. Please try again." or "Payment failed. Please try again.", in colours that are easier to read.
- When a payment has ended, the QR Pass is no longer shown, only the amount and the result.
- The README says where refunds are made: in the Business Portal, under Payments.

### Fixed

- The status address may already contain a query string.
- Requests no longer emit a PHP 8.5 deprecation warning.

### Security

- Redirects are refused.
- Errors and stack traces omit secrets.
- A signed notice without a whole-number time or without a nonce is refused.
- An API secret with a space or line break inside is refused.
- `baseUrl` must be an https address (http only for localhost).

## [1.2026.2] - 2026-12-11

### Added

- Link Pass: `ScanAndPay\Render\checkout()` shows an "Open in Scan & Pay" link under the QR code, so a shopper on a phone can pay in the app with one tap. Turn it off with the new fifth argument `$showLinkPass = false`, or print `ScanAndPay\Render\linkPass()` anywhere; `LINK_PASS_LABEL` is defined.

### Changed

- The checkout page checks the payment status as soon as the shopper returns to it.

## [1.2026.1] - 2026-11-17

### Changed

- Version scheme: one `1.<year>.<build>` per package on every registry (no API change).

## [0.4.3] - 2026-10-23

### Changed

- `Render\checkout()` (and the `scanandpay_checkout()` helper) now draws the
  Scan & Pay till's QR Pass: the amount and currency on top, the QR on white
  with the PayTo PayID logos, and "Scan → Passkey → Paid" under it, matching
  the Node SDK widget. The spinner and "Waiting for payment..." stay.
- The "Pay to" merchant line is gone, and so is the line telling the customer
  to scan with a bank app; the QR alt text no longer mentions a banking app.

## [0.4.2] - 2026-10-17

### Changed

- `payId` is deprecated on `createSession` and is no longer sent to the API.
- `PaymentSession::$payId` is now `?string`.
- Dropped `payId` from README examples.

### Fixed

- `tests/ScanAndPayTest.php` called `createSession()` with the removed
  `amount:` named argument on every test, so `composer test` failed
  outright. Every test, fixture assertion, and the class-level docblock
  sample now use `amountCents:` (integer cents).
- `payId` and `merchantName` are now optional on
  `ScanAndPay::createSession()` and `SessionResource::create()`, and are
  only sent to the API when supplied — the server already resolves both
  from your Business Portal profile.
- `Render\checkout()` now derives the displayed amount from
  `amountCents` instead of the deprecated `amount` field.
- `HttpClient::VERSION` now matches this CHANGELOG (`0.4.1`).

### Documentation

- README: every `createSession` sample now uses `amountCents`; the
  "Amount format" section describes the cents contract instead of float
  dollars.
- README: new **Refunds** section.
- README: the `IdempotencyConflictException` (409) and
  `RateLimitException` (429) error-table rows now say these are
  reserved — the API does not return them today.
- README, `WebhookVerifier` docblock: dropped the "30-day" /
  `webhookSecretRotation` wording, which named a backend behaviour that
  doesn't exist. The SDK keeps accepting `previousWebhookSecret` for as
  long as you pass it; nothing on the server expires it.

## [0.4.1] - 2026-05-13

### Documentation

- README quickstart now lists the exact Integration credentials:
  Merchant ID, API Base URL, API Secret, Webhook Secret.

All notable changes to `scanandpay/php` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this package adheres to [SemVer](https://semver.org/spec/v2.0.0.html)
once it reaches `1.0.0`. Pre-1.0 minor versions may include breaking changes.

## [0.2.2] — 2026-05-06

### Documentation

- README: new **Integration pitfalls** section covering common mistakes
  third-party integrators hit (amount type, idempotency, webhook
  verification timing, terminal-state handling).

## [0.2.1] — 2026-05-05

### Fixed

- **`amount` is now `float` dollars, not `int` cents.** The v0.2.0 assumption
  that the API uses cents was wrong — the Scan & Pay API accepts and returns
  `amount` as a float dollar value (e.g. `19.90` for $19.90). `SessionResource::create()`,
  `ScanAndPay::createSession()`, `PaymentSession::$amount`, and
  `WebhookEvent::$amount` are all now typed `float`.
- `Render\checkout`: removed erroneous `/ 100` from display formatting —
  `$session->amount` is already in dollars.
- Per-session ceiling corrected from 100,000,000 (cents) to 1,000,000.0 (dollars).

### Migration from v0.2.0

```diff
- $client->createSession(amount: 1990, ...);
+ $client->createSession(amount: 19.90, ...);

- $display = number_format($session->amount / 100, 2);
+ $display = number_format($session->amount, 2);
```

## [0.2.0] — 2026-05-04

### Breaking

- **`amount` is now `int` (cents).** The `float $amount` typehint on
  `ScanAndPay::createSession()` and `SessionResource::create()` is now
  `int $amount`. Under `declare(strict_types=1)` (which the SDK uses),
  passing a float now throws `\TypeError`. Migrate by multiplying and
  rounding: `(int) round(19.90 * 100) === 1990`.
- **`PaymentSession::$amount` and `WebhookEvent::$amount` are now `int`.**
  Display-side formatting must divide by 100.
- **Licence changed from MIT to Apache-2.0** to align across all SDKs.
- **HTTP transport never retries 4xx responses.** Previous version had
  no retry layer at all; the new layer adds retries for 5xx + network
  failures only. 408/429 surface immediately as typed exceptions.
- **POST requests retry only when an `Idempotency-Key` header is
  present.** Mutating retries without idempotency are unsafe by default.
  The SDK auto-generates a UUIDv7 key for `createSession`, so this is
  transparent for the standard call path.

### Added

- `Idempotency::uuidv7()` static helper for generating time-ordered
  idempotency keys (RFC 9562).
- `Idempotency-Key` header sent on every `createSession` call. UUIDv7
  by default; pass `idempotencyKey:` to override.
- HTTP transport with retry: exponential backoff with full-half jitter
  (250 → 500 → 1000ms baseline, ±50 % jitter), 3 retries by default.
- Full exception hierarchy mirroring the Node SDK (all extend
  `Exceptions\ScanAndPayException`):
  - `Exceptions\ApiException` — base for non-2xx responses, carries
    `statusCode` + `responseBody`.
  - `Exceptions\AuthenticationException` (HTTP 401)
  - `Exceptions\AuthorizationException` (HTTP 403)
  - `Exceptions\NotFoundException` (HTTP 404)
  - `Exceptions\IdempotencyConflictException` (HTTP 409)
  - `Exceptions\RateLimitException` (HTTP 429)
  - `Exceptions\ServerException` (HTTP 5xx after retry exhaustion)
  - `Exceptions\NetworkException` — transport failure post-retry.
  - `Exceptions\ValidationException` — SDK-side input rejection.
- `WebhookVerifier` is now **rotation-aware**. The constructor accepts an
  optional `$previousWebhookSecret` argument; verification tries `current`
  first then falls back to `previous` for the duration of a rotation
  grace window. Passes through `Resources\WebhooksResource` and
  `ScanAndPay::__construct()` as the `previousWebhookSecret:` named arg.
- Per-session amount ceiling: $1,000,000.00 (100,000,000 cents).
- `source: 'shop-app'` accepted as a first-party platform identifier.
- `LICENSE` (Apache-2.0) at the package root.
- New tests: `IdempotencyTest`, `ExceptionsTest`, `HttpClientRetryTest`.
  `ScanAndPayTest` extended for cents enforcement, idempotency-key
  auto-generation, and Idempotency-Key header capture.
  `WebhookVerifierTest` extended for rotation-aware verification.

### Changed

- `HttpClient::post()` and `HttpClient::get()` now accept an
  `array $extraHeaders` parameter so callers (notably SessionResource)
  can pass `Idempotency-Key`. Existing callers without this argument
  keep working.
- `HttpClient::VERSION` bumped to `'0.2.0'`.
- `Render\checkout` template now divides `$session->amount` by 100 for
  display (since it's now cents).

### Migration notes

```diff
- $client->createSession(amount: 19.90, ...);
+ $client->createSession(amount: 1990, ...);

- } catch (\InvalidArgumentException $e) { ... }
  // Still works — ValidationException IS catchable as
  // ScanAndPayException, but the legacy message-based catches need
  // upgrading to instanceof checks.
+ } catch (\ScanAndPay\Exceptions\ValidationException $e) { ... }

- new WebhookVerifier($current);
+ new WebhookVerifier(
+     webhookSecret: $current,
+     previousWebhookSecret: $previous, // optional, for 30d grace
+ );
```

## [0.1.0] — 2026-05-04

Initial release. Client init, `sessions->create`, `sessions->retrieve`,
`webhooks()->verify`, render helper, WPNonceStore for WordPress.
