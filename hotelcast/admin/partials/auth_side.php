<?php
declare(strict_types=1);

/**
 * 2.11.0 Side panel of the log-in / sign-up / password pages on wide screens: a small 3D wall of screens and what
 * the product does. Hidden on phones (the form comes first there). Not shown for a customer's own branding (?b=).
 */
function auth_side(string $product, string $mode = 'login'): string
{
    $points = [
        ['bi-qr-code-scan', __('QR pairing')], ['bi-joystick', __('Remote control')], ['bi-layout-split', __('Split screen')],
        ['bi-broadcast', __('Live streams')], ['bi-power', __('Power schedules')], ['bi-translate', __('Your language')],
    ];
    $h = '<aside class="auth-side" aria-hidden="true">'
        . '<div class="auth-3d"><div class="a3 a3-l"><i class="bi bi-journal-richtext"></i></div>'
        . '<div class="a3 a3-c"><span class="a3-live">LIVE</span><i class="bi bi-play-circle-fill"></i></div>'
        . '<div class="a3 a3-r"><b>A-25</b></div></div>'
        . '<p class="auth-kicker">' . e($product) . '</p>'
        . '<h2>' . e(__('Every TV screen of your business — controlled from one place')) . '</h2><ul>';
    foreach ($points as [$icon, $label]) {
        $h .= '<li><i class="bi ' . $icon . '"></i> ' . e($label) . '</li>';
    }
    $h .= '</ul>';
    if ($mode === 'signup') {
        $h .= '<p class="auth-note"><i class="bi bi-check-circle-fill"></i> ' . e(__('No payment details needed. Your account is ready in a minute, with sample screens and content.')) . '</p>';
    }
    return $h . '</aside>';
}
