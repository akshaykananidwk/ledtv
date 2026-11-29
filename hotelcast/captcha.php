<?php
/** 2.10.7 Captcha picture for the admin log in, forgot password and free-trial sign-up (core/Captcha.php). */
declare(strict_types=1);
require __DIR__ . '/core/bootstrap.php';

$ctx = is_string($_GET['c'] ?? null) ? $_GET['c'] : '';
if (!in_array($ctx, ['login', 'forgot', 'signup', 'otp'], true)) {
    http_response_code(404);
    exit;
}
Auth::startSession();
Captcha::image($ctx);
