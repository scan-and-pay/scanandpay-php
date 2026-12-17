<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    exit;
}

switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
    case '/redirect':
        if (($_SERVER['HTTP_X_SCANPAY_KEY'] ?? null) === 'fixture-key') {
            error_log('redirect source received key');
        }
        header('Location: http://127.0.0.1:' . (int) $_GET['port'] . '/redirect-target', true, 307);
        return;
    case '/redirect-target':
        error_log('redirect target reached');
        break;
    case '/slow':
        error_log('slow attempt received');
        usleep(1_250_000);
        break;
}

echo '{"success":true}';
