<?php
/** 2.10.7 Captcha picture for the advertiser portal (its own session cookie; core/Captcha.php). */
declare(strict_types=1);
require __DIR__ . '/../core/bootstrap.php';

$ctx = is_string($_GET['c'] ?? null) ? $_GET['c'] : '';
if (!in_array($ctx, ['adv_login', 'adv_signup', 'adv_otp'], true)) {
    http_response_code(404);
    exit;
}
MarketplacePortal::startSession();
Captcha::image($ctx);
