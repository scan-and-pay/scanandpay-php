<?php

declare(strict_types=1);

namespace ScanAndPay\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ScanAndPay\PaymentSession;

use function ScanAndPay\Render\checkout;
use function ScanAndPay\Render\linkPass;

/**
 * The checkout page draws the Scan & Pay till's QR Pass (SHOP-79; spec:
 * docs/design/qr-card-spec.md): the amount and currency on top, the white
 * PayTo PayID card, "Scan → Passkey → Paid" under it, then the status row.
 * No "Pay to" line, no merchant name, no claim that a banking app pays.
 */
final class CheckoutRenderTest extends TestCase
{
    private const QR = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
    private const ALT = 'QR Pass — scan, then confirm with your passkey to pay with PayTo PayID';
    private const POLL_URL = 'https://example.invalid/poll';
    private const SUCCESS_URL = 'https://example.invalid/thanks';
    private const PAY_URL = 'https://pay.scanandpay.com.au/p/SP_SESS_abcdefghijklmnopqrstuvwxyz_';

    /** @param array<string, mixed> $overrides */
    private function session(array $overrides = []): PaymentSession
    {
        return PaymentSession::fromArray($overrides + [
            'sessionId' => 'SP_SESS_render_test',
            'payUrl' => self::PAY_URL,
            'qrUrl' => self::QR,
            'amountCents' => 1990,
            'currency' => 'AUD',
            'reference' => 'ORDER-1001',
            'status' => 'WAITING',
            'merchantName' => 'Test Merchant',
        ]);
    }

    private function render(string $theme = 'light'): string
    {
        return checkout($this->session(), self::POLL_URL, self::SUCCESS_URL, $theme);
    }

    public function testShowsTheAmountAboveTheQrAndTheCaptionBelowIt(): void
    {
        $html = $this->render();

        $amount = strpos($html, '$19.90');
        $currency = strpos($html, 'AUD');
        $qr = strpos($html, self::QR);
        $caption = strpos($html, 'Scan → Passkey → Paid');

        $this->assertNotFalse($amount, 'The amount is shown.');
        $this->assertNotFalse($currency, 'The currency is shown.');
        $this->assertNotFalse($qr, 'The QR is shown.');
        $this->assertNotFalse($caption, 'The caption is shown.');
        $this->assertLessThan($qr, $amount, 'The amount sits above the QR.');
        $this->assertLessThan($qr, $currency, 'The currency sits above the QR.');
        $this->assertGreaterThan($qr, $caption, 'The caption sits under the QR.');
    }

    public function testTheCardCarriesThePayToPayIdRailAndTheLockedQrAlt(): void
    {
        $html = $this->render();

        $payTo = strpos($html, 'alt="PayTo"');
        $payId = strpos($html, 'alt="PayID"');
        $qr = strpos($html, self::QR);

        $this->assertNotFalse($payTo, 'The PayTo wordmark is shown.');
        $this->assertNotFalse($payId, 'The PayID wordmark is shown.');
        $this->assertLessThan($payId, $payTo, 'PayTo comes first, PayID second.');
        $this->assertLessThan($qr, $payId, 'The rail sits above the QR inside the card.');
        $this->assertStringContainsString('alt="' . self::ALT . '"', $html);
        $this->assertStringContainsString('width: var(--scanpay-qr-size, 234px)', $html);
        $this->assertStringContainsString('aspect-ratio: 1 / 1', $html);
        $this->assertStringContainsString('image-rendering: pixelated', $html);
    }

    public function testNoPayToLineNoMerchantNameNoBankingAppClaim(): void
    {
        $html = $this->render();

        $this->assertStringNotContainsString('Pay to', $html);
        $this->assertStringNotContainsString('bank app', $html);
        $this->assertDoesNotMatchRegularExpression('/bank(ing)? app/i', $html);
        $this->assertStringNotContainsString('Scan with any', $html);
        $this->assertStringNotContainsString('Test Merchant', $html, 'The merchant name is not shown above the QR.');
    }

    public function testKeepsTheSpinnerTheWaitingTextAndThePollingScript(): void
    {
        $html = $this->render();

        $this->assertStringContainsString('class="scanpay-spinner"', $html);
        $this->assertStringContainsString('Waiting for payment...', $html);
        $this->assertStringContainsString('id="scanpay-status-SP_SESS_render_test"', $html);
        $this->assertStringContainsString('const sessionId = "SP_SESS_render_test";', $html);
        $this->assertStringContainsString('const pollUrl = ' . json_encode(self::POLL_URL) . ';', $html);
        $this->assertStringContainsString('const successUrl = ' . json_encode(self::SUCCESS_URL) . ';', $html);
        $this->assertStringContainsString('fetch(statusUrl(pollUrl, sessionId, document.baseURI))', $html);
        $this->assertSame(1, preg_match('/<script>\s*(.*)\s*<\/script>/s', $html, $script));
        $this->assertStringNotContainsString('<span', $script[1]);
        $this->assertStringContainsString('Payment Successful', $script[1]);
        $this->assertStringContainsString('Payment expired. Please try again.', $script[1]);
        $this->assertStringContainsString('Payment failed. Please try again.', $script[1]);
    }

    public function testTheWaitingRowReceivesTheExpiryWithoutALiveRegion(): void
    {
        $expiresAt = '2026-12-16T00:04:59Z';
        $html = checkout($this->session(['expiresAt' => $expiresAt]), self::POLL_URL);

        $this->assertStringContainsString('role="timer"', $html);
        $this->assertStringContainsString('data-expires-at="' . $expiresAt . '"', $html);
        $this->assertStringContainsString('font-variant-numeric: tabular-nums', $html);
        $this->assertStringNotContainsString('aria-live', $html);
    }

    public function testTheSmallCodeIsOnlyForTouchPhones(): void
    {
        $this->assertStringContainsString(
            '@media (hover: none) and (pointer: coarse) and (max-width: 599px), (hover: none) and (pointer: coarse) and (max-height: 599px)',
            $this->render()
        );
    }

    public function testTheWhiteCardIsTheOnlyCardAndTheDarkThemeOnlyChangesTheText(): void
    {
        $light = $this->render('light');
        $dark = $this->render('dark');

        $this->assertStringContainsString('color: #0A0118', $light);
        $this->assertStringContainsString('color: #ffffff', $dark);
        $this->assertStringNotContainsString('background: #0A0118', $dark, 'No themed outer box.');
        $this->assertStringNotContainsString('box-shadow: 0 4px 20px', $light, 'No outer box shadow.');
        $this->assertStringContainsString('background: #ffffff', $dark, 'The QR card stays white on dark.');
    }

    public function testEscapesTheSessionIdInTheContainerId(): void
    {
        $html = checkout($this->session(['sessionId' => '"><x>']), self::POLL_URL);

        $this->assertStringContainsString('id="scanpay-container-&quot;&gt;&lt;x&gt;"', $html);
        $this->assertStringNotContainsString('id="scanpay-container-"><x>', $html);
    }

    public function testTheGlobalHelperRendersTheSamePage(): void
    {
        $session = $this->session();

        $this->assertSame(
            checkout($session, self::POLL_URL),
            scanandpay_checkout($session, pollUrl: self::POLL_URL)
        );
    }

    public function testTheFourArgumentCheckoutDrawsOneLinkBetweenTheQrAndCaption(): void
    {
        $html = $this->render();
        $anchors = $this->linkAnchors($html);

        $this->assertCount(1, $anchors);
        $this->assertStringContainsString('href="' . self::PAY_URL . '"', $anchors[0]);
        $this->assertStringContainsString('target="_blank"', $anchors[0]);
        $this->assertMatchesRegularExpression('/rel="(?=[^"]*noopener)(?=[^"]*noreferrer)[^"]*"/', $anchors[0]);
        $this->assertStringContainsString('>Open in Scan &amp; Pay</a>', $anchors[0]);
        $this->assertStringContainsString(self::QR, $html);
        $this->assertGreaterThan(strpos($html, self::QR), strpos($html, $anchors[0]));
        $this->assertLessThan(strpos($html, 'Scan → Passkey → Paid'), strpos($html, $anchors[0]));
    }

    public function testDisablingLinkPassKeepsTheQr(): void
    {
        $this->assertCount(1, $this->linkAnchors($this->render()));
        $html = checkout($this->session(), self::POLL_URL, self::SUCCESS_URL, 'light', false);

        $this->assertSame([], $this->linkAnchors($html));
        $this->assertStringContainsString(self::QR, $html);
        $this->assertSame($html, scanandpay_checkout($this->session(), self::POLL_URL, self::SUCCESS_URL, 'light', false));
    }

    #[RunInSeparateProcess]
    public function testLinkPassRendererCanBeRequiredTwice(): void
    {
        require __DIR__ . '/../src/Render/link_pass.php';
        require __DIR__ . '/../src/Render/link_pass.php';

        $this->assertStringContainsString('>Open in Scan &amp; Pay</a>', linkPass($this->session()));
    }

    public static function terminalCases(): array
    {
        return [
            'paid light' => ['PAID', 'light', '<span style="font-weight: 700;"><span style="color: #1E8E5A;">✓</span> Payment Successful</span>', null],
            'paid dark' => ['PAID', 'dark', '<span style="font-weight: 700;"><span style="color: #2bc48a;">✓</span> Payment Successful</span>', null],
            'expired light' => ['EXPIRED', 'light', '<span style="color: #C62828;">✕ Payment expired. Please try again.</span>', 'EXPIRED'],
            'expired dark' => ['EXPIRED', 'dark', '<span style="color: #ff4d4d;">✕ Payment expired. Please try again.</span>', 'EXPIRED'],
            'failed light' => ['FAILED', 'light', '<span style="color: #C62828;">✕ Payment failed. Please try again.</span>', 'FAILED'],
            'failed dark' => ['FAILED', 'dark', '<span style="color: #ff4d4d;">✕ Payment failed. Please try again.</span>', 'FAILED'],
        ];
    }

    #[DataProvider('terminalCases')]
    public function testTerminalCheckoutHidesQrStepsLinkAndPollingAndShowsResult(
        string $status,
        string $theme,
        string $expectedResult,
        ?string $forbiddenStatusWord
    ): void {
        $html = checkout($this->session(['status' => $status]), self::POLL_URL, self::SUCCESS_URL, $theme);

        $this->assertStringContainsString('$19.90', $html);
        $this->assertStringContainsString('AUD', $html);
        $this->assertSame([], $this->linkAnchors($html));
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('Scan → Passkey → Paid', $html);
        $this->assertStringNotContainsString('scanpay-spinner', $html);
        $this->assertStringNotContainsString('setInterval', $html);
        $this->assertStringNotContainsString('fetch(', $html);
        $this->assertStringContainsString($expectedResult, $html);
        if ($status === 'PAID') {
            $this->assertStringContainsString('<script>', $html);
            $this->assertStringContainsString('const successUrl = ' . json_encode(self::SUCCESS_URL) . ';', $html);
            $this->assertStringContainsString('setTimeout(() => window.location.href = successUrl, 1500);', $html);
        } else {
            $this->assertStringNotContainsString('<script>', $html);
        }
        if ($forbiddenStatusWord !== null) {
            $this->assertStringNotContainsString($forbiddenStatusWord, $html);
        }
    }

    public function testAlreadyPaidWithoutSuccessUrlOmitsScript(): void
    {
        $html = checkout($this->session(['status' => 'PAID']), self::POLL_URL, null);

        $this->assertStringContainsString('Payment Successful', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public static function nonTerminalStatuses(): array
    {
        return [
            'lowercase waiting' => [['status' => 'waiting']],
            'processing' => [['status' => 'PROCESSING']],
            'empty text' => [['status' => '']],
            'number' => [['status' => 123]],
            'missing status' => [[]],
        ];
    }

    /** @param array<string, mixed> $statusOverride */
    #[DataProvider('nonTerminalStatuses')]
    public function testUnknownOrMissingStatusRendersAsWaiting(array $statusOverride): void
    {
        $raw = [
            'sessionId' => 'SP_SESS_render_test',
            'payUrl' => self::PAY_URL,
            'qrUrl' => self::QR,
            'amountCents' => 1990,
            'currency' => 'AUD',
            'reference' => 'ORDER-1001',
            'merchantName' => 'Test Merchant',
        ] + $statusOverride;
        $html = checkout(PaymentSession::fromArray($raw), self::POLL_URL, self::SUCCESS_URL);

        $markupWithoutScript = preg_replace('/<script>[\s\S]*?<\/script>/', '', $html) ?? $html;

        $this->assertStringContainsString('class="scanpay-qr-image"', $markupWithoutScript);
        $this->assertStringContainsString('Scan → Passkey → Paid', $markupWithoutScript);
        $this->assertCount(1, $this->linkAnchors($markupWithoutScript));
        $this->assertStringContainsString('class="scanpay-spinner"', $markupWithoutScript);
        $this->assertStringContainsString('Waiting for payment...', $markupWithoutScript);
        $this->assertStringContainsString('<script>', $html);
        $this->assertStringNotContainsString('Payment failed', $markupWithoutScript);
    }

    public static function invalidPayUrls(): array
    {
        return [
            'plain HTTP' => [str_replace('https:', 'http:', self::PAY_URL)],
            'query string' => [self::PAY_URL . '?q=1'],
            'fragment' => [self::PAY_URL . '#checkout'],
            'trailing newline' => [self::PAY_URL . "\n"],
            'userinfo' => ['https://a@b/p/SP_SESS_abcdefghijklmnopqrstuvwxyz_'],
            'port' => ['https://pay.example.test:8443/p/SP_SESS_abcdefghijklmnopqrstuvwxyz_'],
            'bad ID' => ['https://pay.example.test/p/SP_SESS_abcdefghijklmnopqrstuvwxyz!'],
            'short ID' => ['https://pay.scanandpay.com.au/p/SP_SESS_short'],
            'javascript' => ['javascript:void(0)'],
            'data URL' => ['data:text/html,checkout'],
            'missing URL' => [''],
        ];
    }

    #[DataProvider('invalidPayUrls')]
    public function testInvalidPayUrlOmitLinksAndKeepTheQr(string $payUrl): void
    {
        $this->assertNotSame('', linkPass($this->session()));
        $session = $this->session(['payUrl' => $payUrl]);
        $html = checkout($session, self::POLL_URL);

        $this->assertSame('', linkPass($session));
        $this->assertSame([], $this->linkAnchors($html));
        $this->assertStringContainsString(self::QR, $html);
    }

    public function testRendersTheSamePayUrlOnAnotherHttpsHost(): void
    {
        $payUrl = 'https://pay.example.test/p/SP_SESS_abcdefghijklmnopqrstuvwxyz_';
        $session = $this->session(['payUrl' => $payUrl]);

        $this->assertStringContainsString('href="' . $payUrl . '"', linkPass($session));
        $this->assertStringContainsString('href="' . $payUrl . '"', checkout($session, self::POLL_URL));
    }

    public function testCustomAttributesAreFilteredAndEscaped(): void
    {
        $session = $this->session(['sessionId' => '"><test>']);
        $link = linkPass($session, label: 'Open <payment>', attributes: [
            'class' => 'merchant-link',
            'id' => 'merchant"link',
            'data-merchant' => '<checkout>',
            'data-scanpay-link-pass' => 'override',
            'href' => 'https://example.invalid',
            'target' => '_self',
            'onclick' => 'ignore()',
            'ONCLICK' => 'ignore_uppercase()',
            'Style' => 'ignored-color: red',
            'srcdoc' => 'ignored source',
            'data-' => 'ignored bare prefix',
            42 => 'ignored integer',
        ]);

        $this->assertStringContainsString('href="' . self::PAY_URL . '"', $link);
        $this->assertStringContainsString('class="scanpay-link-pass merchant-link"', $link);
        $this->assertStringContainsString('id="merchant&quot;link"', $link);
        $this->assertStringContainsString('data-merchant="&lt;checkout&gt;"', $link);
        $this->assertStringContainsString('data-scanpay-link-pass="&quot;&gt;&lt;test&gt;"', $link);
        $this->assertSame(1, substr_count($link, 'data-scanpay-link-pass='));
        $this->assertStringContainsString('target="_blank"', $link);
        $this->assertStringContainsString('>Open &lt;payment&gt;</a>', $link);
        $this->assertStringNotContainsString('example.invalid', $link);
        $this->assertStringNotContainsString('_self', $link);
        $this->assertDoesNotMatchRegularExpression('/\bonclick\s*=/i', $link);
        $this->assertStringNotContainsString('Style=', $link);
        $this->assertStringNotContainsString('srcdoc=', $link);
        $this->assertStringNotContainsString('data-=', $link);
        $this->assertStringNotContainsString('42=', $link);
        $this->assertStringNotContainsString(' style=', $link);
    }

    public function testCustomStyleMergesWithTheDefaultLook(): void
    {
        $link = linkPass($this->session(), attributes: ['style' => 'font-size: 18px']);

        $this->assertStringContainsString('class="scanpay-link-pass"', $link);
        $this->assertStringContainsString('data-scanpay-link-pass-default', $link);
        $this->assertSame(1, substr_count($link, ' style='));
        $this->assertStringContainsString('min-height: var(--scanpay-link-height, 44px)', $link);
        $this->assertStringContainsString('font-size: 18px', $link);
        $this->assertLessThan(strpos($link, 'font-size: 18px'), strpos($link, 'font-size: var('));
    }

    public function testEmptyClassUsesTheDefaultLook(): void
    {
        $link = linkPass($this->session(), attributes: ['class' => '']);

        $this->assertStringContainsString('class="scanpay-link-pass"', $link);
        $this->assertStringContainsString('data-scanpay-link-pass-default', $link);
        $this->assertStringContainsString('min-height: var(--scanpay-link-height, 44px)', $link);
    }

    public function testCustomClassAndStyleReplaceTheDefaultLook(): void
    {
        $link = linkPass($this->session(), attributes: ['class' => 'merchant-link', 'style' => 'font-size: 18px']);

        $this->assertStringContainsString('class="scanpay-link-pass merchant-link"', $link);
        $this->assertStringContainsString('style="font-size: 18px"', $link);
        $this->assertStringNotContainsString('data-scanpay-link-pass-default', $link);
        $this->assertStringNotContainsString('min-height', $link);
    }

    private function linkAnchors(string $html): array
    {
        preg_match_all('/<a [^>]*class="[^"]*\bscanpay-link-pass\b[^>]*"[^>]*>[^<]*<\/a>/', $html, $matches);

        return $matches[0];
    }
}
