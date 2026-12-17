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
    $dangerColor = $theme === 'dark' ? '#ff4d4d' : '#C62828';
    $successColor = $theme === 'dark' ? '#2bc48a' : '#1E8E5A';
    $accentColor = '#008080'; // Scan & Pay Teal
    $isWaiting = !in_array($session->status, ['PAID', 'FAILED', 'EXPIRED'], true);
    $paidHtml = '<span style="font-weight: 700;"><span style="color: ' . $successColor . ';">✓</span> Payment Successful</span>';
    $expiredHtml = '<span style="color: ' . $dangerColor . ';">✕ Payment expired. Please try again.</span>';
    $failedHtml = '<span style="color: ' . $dangerColor . ';">✕ Payment failed. Please try again.</span>';
    $resultHtml = $session->status === 'PAID'
        ? $paidHtml
        : ($session->status === 'EXPIRED' ? $expiredHtml : $failedHtml);

    ob_start();
    ?>
    <div id="scanpay-container-<?= htmlspecialchars($sessionId) ?>" class="scanpay-checkout"
         style="font-family: Outfit, system-ui, -apple-system, sans-serif; max-width: 400px; margin: 20px auto; color: <?= $textColor ?>; text-align: center;">
        
        <div style="margin-bottom: 20px;">
            <div style="font-size: 36px; font-weight: 800;">$<?= $amount ?></div>
            <div style="font-size: 14px; font-weight: 600; opacity: 0.75;"><?= htmlspecialchars($currency) ?></div>
        </div>

        <?php if ($isWaiting): ?>
            <div data-scanpay-qr-card style="background: #ffffff; padding: 20px; border-radius: 16px; display: inline-flex; flex-direction: column; align-items: center; gap: 16px; margin-bottom: 20px; border: 1px solid #eeeeee; box-shadow: 0 12px 24px rgba(0,0,0,0.10); box-sizing: border-box; max-width: 100%;">
                <div style="display: flex; align-items: center; justify-content: center; gap: 14px;">
                    <img src="<?= htmlspecialchars($paytoWordmarkUrl) ?>" alt="PayTo" style="height: 22px; width: auto; display: block;" loading="eager" decoding="sync">
                    <span aria-hidden="true" style="height: 20px; width: 1px; background: #d1d5db;"></span>
                    <img src="<?= htmlspecialchars($payidWordmarkUrl) ?>" alt="PayID" style="height: 22px; width: auto; display: block;" loading="eager" decoding="sync">
                </div>
                <img class="scanpay-qr-image" src="<?= htmlspecialchars($qrUrl) ?>" alt="QR Pass — scan, then confirm with your passkey to pay with PayTo PayID" style="display: block; width: var(--scanpay-qr-size, 234px); height: auto; max-width: 100%; aspect-ratio: 1 / 1; image-rendering: pixelated;">
            </div>

            <?php if ($showLinkPass): ?>
                <?= linkPass($session, $theme) ?>
            <?php endif; ?>

            <div data-scanpay-steps style="font-size: 14px; font-weight: 700; letter-spacing: 0.5px; opacity: 0.75; text-align: center; margin-bottom: 20px;">
                Scan → Passkey → Paid
            </div>
        <?php endif; ?>

        <div id="scanpay-status-<?= htmlspecialchars($sessionId) ?>" style="display: flex; align-items: center; justify-content: center; gap: 10px; font-size: 14px; font-weight: 500;">
            <?php if ($isWaiting): ?>
                <div class="scanpay-spinner" style="width: 18px; height: 18px; border: 2px solid <?= $accentColor ?>; border-top-color: transparent; border-radius: 50%; animation: scanpay-spin 0.8s linear infinite;"></div>
                <span role="timer" data-expires-at="<?= htmlspecialchars($session->expiresAt ?? '') ?>" style="font-variant-numeric: tabular-nums;">Waiting for payment...</span>
            <?php else: ?>
                <?= $resultHtml ?>
            <?php endif; ?>
        </div>

        <style>
            @keyframes scanpay-spin { to { transform: rotate(360deg); } }
            @media (hover: none) and (pointer: coarse) and (max-width: 599px), (hover: none) and (pointer: coarse) and (max-height: 599px) {
                .scanpay-checkout .scanpay-qr-image { --scanpay-qr-size: 176px; }
            }
        </style>

        <?php if ($isWaiting): ?>
        <script>
            (function() {
                const sessionId = <?= json_encode($sessionId) ?>;
                const pollUrl = <?= json_encode($pollUrl) ?>;
                const successUrl = <?= json_encode($successUrl) ?>;
                const container = document.getElementById('scanpay-container-' + sessionId);
                const statusEl = document.getElementById('scanpay-status-' + sessionId);
                const qrCard = container.querySelector('[data-scanpay-qr-card]');
                const link = container.querySelector('[data-scanpay-link-pass]');
                const steps = container.querySelector('[data-scanpay-steps]');
                const waiting = statusEl.querySelector('[role="timer"]');
                const waitingLabel = waiting.textContent;
                const expiresAt = Date.parse(waiting.dataset.expiresAt);
                let countdownTimer;
                let stopped = false;
                let inFlight = false;

                function stopCountdown() {
                    clearInterval(countdownTimer);
                }

                function updateCountdown() {
                    if (!waiting.isConnected) {
                        stopCountdown();
                        return false;
                    }
                    const seconds = Math.ceil((expiresAt - Date.now()) / 1000);
                    const countingDown = Number.isFinite(seconds) && seconds > 0;
                    const expiring = countingDown && seconds <= 60;
                    const timeLeft = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
                    waiting.textContent = countingDown ? `Waiting for payment · Expires in ${timeLeft}` : waitingLabel;
                    waiting.style.fontWeight = countingDown ? '700' : '';
                    waiting.style.opacity = countingDown && !expiring ? '0.75' : '1';
                    waiting.style.color = expiring ? '<?= $dangerColor ?>' : '';
                    if (!countingDown) stopCountdown();
                    return countingDown;
                }

                function startCountdown() {
                    if (updateCountdown()) countdownTimer = setInterval(updateCountdown, 1000);
                }

                function stopPolling() {
                    stopped = true;
                    clearInterval(pollInterval);
                    stopCountdown();
                    document.removeEventListener('visibilitychange', onVisibilityChange);
                    window.removeEventListener('pageshow', onPageShow);
                    window.removeEventListener('pagehide', stopCountdown);
                    if (qrCard) qrCard.remove();
                    if (link) link.remove();
                    if (steps) steps.remove();
                }

                function onVisibilityChange() {
                    if (!stopped && document.visibilityState === 'visible') void poll();
                }

                function onPageShow(event) {
                    if (!stopped && event.persisted) {
                        startCountdown();
                        void poll();
                    }
                }

                function statusUrl(pollUrl, sessionId, baseUrl) {
                    const url = new URL(pollUrl, baseUrl);
                    // Read the merchant query verbatim and encode only a new session value.
                    const queryPattern = /^[^?#]*\?([^#]*)/;
                    const merchantQuery = queryPattern.exec(pollUrl)?.[1];
                    const query = merchantQuery
                        ?? (url.search ? queryPattern.exec(baseUrl)?.[1] : undefined)
                        ?? '';
                    const encodedValue = new URLSearchParams({ sessionId }).toString().slice('sessionId='.length);
                    let found = false;
                    const pairs = (query ? query.split('&') : []).flatMap(pair => {
                        const value = new URLSearchParams('&' + pair).get('sessionId');
                        if (value === null) return [pair];
                        if (found) return [];
                        found = true;
                        if (value === sessionId) return [pair];
                        const name = pair.split('=', 1)[0];
                        return [name + '=' + encodedValue];
                    });
                    if (!found) pairs.push('sessionId=' + encodedValue);
                    const updatedQuery = pairs.join('&');
                    if (updatedQuery === merchantQuery) return pollUrl;

                    const absoluteUrl = /^[a-z][a-z\d+.-]*:\/\//i.test(pollUrl) ? pollUrl : url.href;
                    const address = absoluteUrl.split(/[?#]/, 1)[0];
                    const fragment = pollUrl.match(/#[\s\S]*$/)?.[0] ?? '';
                    return address + '?' + updatedQuery + fragment;
                }

                async function poll() {
                    if (stopped || inFlight) return;
                    inFlight = true;

                    try {
                        const response = await fetch(statusUrl(pollUrl, sessionId, document.baseURI));
                        const data = await response.json();
                        const nextStatus = data?.status;
                        if (nextStatus === 'PAID') {
                            stopPolling();
                            statusEl.innerHTML = <?= json_encode($paidHtml, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
                            if (successUrl) {
                                setTimeout(() => window.location.href = successUrl, 1500);
                            }
                        } else if (nextStatus === 'EXPIRED') {
                            stopPolling();
                            statusEl.innerHTML = <?= json_encode($expiredHtml, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
                        } else if (nextStatus === 'FAILED') {
                            stopPolling();
                            statusEl.innerHTML = <?= json_encode($failedHtml, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
                        }
                    } catch {
                        console.error('Scan & Pay status check failed.');
                    } finally {
                        inFlight = false;
                    }
                }

                const pollInterval = setInterval(poll, 3000);
                startCountdown();
                document.addEventListener('visibilitychange', onVisibilityChange);
                window.addEventListener('pageshow', onPageShow);
                window.addEventListener('pagehide', stopCountdown);
            })();
        </script>
        <?php elseif ($session->status === 'PAID' && $successUrl !== null && $successUrl !== ''): ?>
        <script>
            (function() {
                const successUrl = <?= json_encode($successUrl) ?>;
                setTimeout(() => window.location.href = successUrl, 1500);
            })();
        </script>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

