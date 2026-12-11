<?php

declare(strict_types=1);

namespace ScanAndPay\Render;

use ScanAndPay\PaymentSession;

require_once __DIR__ . '/link_pass.php';

/**
 * Renders a standard Scan & Pay checkout component: the same QR Pass the
 * Scan & Pay till shows (docs/design/qr-card-spec.md).
 *
 * This helper generates a responsive container with:
 * 1. The amount and currency on top.
 * 2. The white PayTo PayID card holding the QR code, with "Scan → Passkey → Paid"
 *    under it.
 * 3. A "Waiting for payment" spinner.
 * 4. Automatic polling logic that redirects or fires a callback on success.
 */
function checkout(
    PaymentSession $session,
    string $pollUrl,
    ?string $successUrl = null,
    string $theme = 'light',
    bool $showLinkPass = true
): string {
    $qrUrl = $session->qrUrl;
    $sessionId = $session->sessionId;
    // PaymentSession::$amountCents is an integer number of cents — format as dollars.
    $amount = number_format($session->amountCents / 100, 2);
    $currency = $session->currency;

    // The PayTo │ PayID rail on the white card: the black artwork, hosted by Scan & Pay.
    $paytoWordmarkUrl = 'https://shop.scanandpay.com.au/PayTo_wordmark-Black-WEB.png';
    $payidWordmarkUrl = 'https://shop.scanandpay.com.au/PayID_wordmark-Black.png';

    $textColor = $theme === 'dark' ? '#ffffff' : '#0A0118';
    $accentColor = '#008080'; // Scan & Pay Teal

    ob_start();
    ?>
    <div id="scanpay-container-<?= htmlspecialchars($sessionId) ?>" class="scanpay-checkout"
         style="font-family: Outfit, system-ui, -apple-system, sans-serif; max-width: 400px; margin: 20px auto; color: <?= $textColor ?>; text-align: center;">
        
        <div style="margin-bottom: 20px;">
            <div style="font-size: 36px; font-weight: 800;">$<?= $amount ?></div>
            <div style="font-size: 14px; font-weight: 600; opacity: 0.75;"><?= htmlspecialchars($currency) ?></div>
        </div>

        <div style="background: #ffffff; padding: 20px; border-radius: 16px; display: inline-flex; flex-direction: column; align-items: center; gap: 16px; margin-bottom: 20px; border: 1px solid #eeeeee; box-shadow: 0 12px 24px rgba(0,0,0,0.10); box-sizing: border-box; max-width: 100%;">
            <div style="display: flex; align-items: center; justify-content: center; gap: 14px;">
                <img src="<?= htmlspecialchars($paytoWordmarkUrl) ?>" alt="PayTo" style="height: 22px; width: auto; display: block;" loading="eager" decoding="sync">
                <span aria-hidden="true" style="height: 20px; width: 1px; background: #d1d5db;"></span>
                <img src="<?= htmlspecialchars($payidWordmarkUrl) ?>" alt="PayID" style="height: 22px; width: auto; display: block;" loading="eager" decoding="sync">
            </div>
            <img class="scanpay-qr-image" src="<?= htmlspecialchars($qrUrl) ?>" alt="QR Pass — scan, then confirm with your passkey to pay with PayTo PayID" style="display: block; width: 240px; height: auto; max-width: 100%; aspect-ratio: 1 / 1; image-rendering: pixelated;">
        </div>

        <?php if ($showLinkPass && !in_array($session->status, ['PAID', 'FAILED', 'EXPIRED'], true)): ?>
            <?= linkPass($session, $theme) ?>
        <?php endif; ?>

        <div style="font-size: 14px; font-weight: 700; letter-spacing: 0.5px; opacity: 0.75; text-align: center; margin-bottom: 20px;">
            Scan → Passkey → Paid
        </div>

        <div id="scanpay-status-<?= htmlspecialchars($sessionId) ?>" style="display: flex; align-items: center; justify-content: center; gap: 10px; font-size: 14px; font-weight: 500;">
            <div class="scanpay-spinner" style="width: 18px; height: 18px; border: 2px solid <?= $accentColor ?>; border-top-color: transparent; border-radius: 50%; animation: scanpay-spin 0.8s linear infinite;"></div>
            Waiting for payment...
        </div>

        <style>
            @keyframes scanpay-spin { to { transform: rotate(360deg); } }
            @media (hover: none) and (pointer: coarse) {
                .scanpay-checkout .scanpay-qr-image { width: 176px !important; }
            }
        </style>

        <script>
            (function() {
                const sessionId = <?= json_encode($sessionId) ?>;
                const pollUrl = <?= json_encode($pollUrl) ?>;
                const successUrl = <?= json_encode($successUrl) ?>;
                const container = document.getElementById('scanpay-container-' + sessionId);
                const statusEl = document.getElementById('scanpay-status-' + sessionId);
                const link = container.querySelector('[data-scanpay-link-pass]');
                let stopped = false;
                let inFlight = false;

                function stopPolling() {
                    stopped = true;
                    clearInterval(pollInterval);
                    document.removeEventListener('visibilitychange', onVisibilityChange);
                    window.removeEventListener('pageshow', onPageShow);
                    if (link) link.style.display = 'none';
                }

                function onVisibilityChange() {
                    if (!stopped && document.visibilityState === 'visible') void poll();
                }

                function onPageShow(event) {
                    if (!stopped && event.persisted) void poll();
                }

                async function poll() {
                    if (stopped || inFlight) return;
                    inFlight = true;

                    try {
                        const response = await fetch(pollUrl + '?sessionId=' + sessionId);
                        const data = await response.json();

                        if (data.status === 'PAID') {
                            stopPolling();
                            statusEl.innerHTML = '<span style="color: #2bc48a;">✓ Payment Successful</span>';
                            
                            if (successUrl) {
                                setTimeout(() => window.location.href = successUrl, 1500);
                            }
                        } else if (data.status === 'EXPIRED' || data.status === 'FAILED') {
                            stopPolling();
                            statusEl.innerHTML = '<span style="color: #ff4d4d;">✕ Payment ' + data.status + '</span>';
                        }
                    } catch {
                        console.error('Scan & Pay status check failed.');
                    } finally {
                        inFlight = false;
                    }
                }

                const pollInterval = setInterval(poll, 3000);
                document.addEventListener('visibilitychange', onVisibilityChange);
                window.addEventListener('pageshow', onPageShow);
            })();
        </script>
    </div>
    <?php
    return ob_get_clean();
}

