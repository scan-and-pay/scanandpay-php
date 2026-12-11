<?php

declare(strict_types=1);

namespace ScanAndPay\Render;

use ScanAndPay\PaymentSession;

if (!function_exists(__NAMESPACE__ . '\\linkPass')) {
    define(__NAMESPACE__ . '\\LINK_PASS_LABEL', 'Open in Scan & Pay');

    function linkPass(
        PaymentSession $session,
        string $theme = 'light',
        ?string $label = null,
        array $attributes = []
    ): string {
        if (!preg_match('~\Ahttps://[A-Za-z0-9.-]+/p/SP_SESS_[A-Za-z0-9_-]{27}\z~', $session->payUrl)) {
            return '';
        }

        $class = is_scalar($attributes['class'] ?? null) ? trim((string) $attributes['class']) : '';
        $customStyle = is_scalar($attributes['style'] ?? null) ? trim((string) $attributes['style']) : '';
        $html = '<a href="' . htmlspecialchars($session->payUrl) . '"'
            . ' class="' . htmlspecialchars(trim('scanpay-link-pass ' . $class)) . '"'
            . ' data-scanpay-link-pass="' . htmlspecialchars($session->sessionId) . '"'
            . ' target="_blank" rel="noopener noreferrer"';

        $useDefaultLook = $class === '';
        $style = $customStyle;
        if ($useDefaultLook) {
            $color = $theme === 'dark' ? '#ffffff' : '#008080';
            $html .= ' data-scanpay-link-pass-default';
            $style = 'display: flex; align-items: center; justify-content: center; box-sizing: border-box;'
                . ' width: var(--scanpay-link-width, fit-content); max-width: 100%; min-height: var(--scanpay-link-height, 44px);'
                . ' margin: 0 auto 20px; padding: 8px 16px; border: 1px solid #008080; border-radius: 8px;'
                . ' color: var(--scanpay-link-color, ' . $color . '); background: var(--scanpay-link-background, transparent);'
                . ' font-family: Outfit, system-ui, -apple-system, sans-serif; font-size: var(--scanpay-link-font-size, 16px);'
                . ' font-weight: 600; text-align: center; text-decoration: none; overflow-wrap: anywhere;'
                . ($customStyle === '' ? '' : ' ' . $customStyle);
        }
        if ($style !== '') {
            $html .= ' style="' . htmlspecialchars($style) . '"';
        }

        foreach ($attributes as $name => $value) {
            if (!is_string($name) || !is_scalar($value) || $name === 'data-scanpay-link-pass' || $name === 'data-scanpay-link-pass-default') {
                continue;
            }
            if ($name === 'id' || preg_match('/\Adata-[a-z0-9_.:-]+\z/', $name)) {
                $html .= ' ' . $name . '="' . htmlspecialchars((string) $value) . '"';
            }
        }

        $html .= '>' . htmlspecialchars($label ?? LINK_PASS_LABEL) . '</a>';
        if ($useDefaultLook) {
            $html .= <<<'HTML'
            <style>
                [data-scanpay-link-pass-default]:focus-visible {
                    outline: 2px solid currentColor;
                    outline-offset: -4px;
                }
                @media (hover: none) and (pointer: coarse) {
                    [data-scanpay-link-pass-default] {
                        --scanpay-link-width: 100%;
                        --scanpay-link-height: 48px;
                        --scanpay-link-font-size: 17px;
                        --scanpay-link-color: #ffffff;
                        --scanpay-link-background: #008080;
                    }
                }
            </style>
            HTML;
        }

        return $html;
    }
}
