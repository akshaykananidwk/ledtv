<?php
declare(strict_types=1);

/**
 * 2.10.7 Captcha against bots and scripts (docs/modules/captcha.md). Self-hosted, no outside service and nothing
 * loaded from other sites: a picture of 5 distorted characters drawn with GD (fallback without GD: a small sum).
 *
 * Asked on: customer / owner log in (admin/login.php — not for staff accounts of a customer: staff, reception,
 * manager and custom roles), forgot password, the free-trial sign-up form and its "send the code again" (OTP), and
 * the advertiser portal (sign-up, log in, send the code again). Every form also carries a hidden honeypot field.
 *
 * The answer lives in the visitor's session per form (context), hashed, valid 10 minutes, and is single-use: each
 * check — right or wrong — needs a new picture, so a script cannot try many answers against one picture.
 * Super Admin → Platform settings → Security switches it off (default on).
 *
 * Tests: inside a test sandbox the captcha is off unless the config sets 'captcha_test' (a fixed answer).
 */
final class Captcha
{
    public const CONTEXTS = ['login', 'forgot', 'signup', 'otp', 'adv_login', 'adv_signup', 'adv_otp'];
    public const TTL = 600;
    public const HONEYPOT = 'hc_website';
    private const CHARS = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // no 0/O, 1/I/L
    private const LEN = 5;
    private const W = 170;
    private const H = 56;

    private static function sandbox(): bool
    {
        return defined('HC_TESTING') || str_contains(HC_ROOT, 'hotelcast_sandbox_');
    }

    private static function testCode(): string
    {
        return self::sandbox() ? strtoupper(trim((string) Config::get('captcha_test', ''))) : '';
    }

    public static function enabled(): bool
    {
        if (self::sandbox() && self::testCode() === '') {
            return false;
        }
        return (string) Settings::platform('captcha_enabled', '1') !== '0';
    }

    /** 'image' (GD) or 'math' (no GD). */
    public static function mode(): string
    {
        return function_exists('imagecreatetruecolor') && function_exists('imagepng') ? 'image' : 'math';
    }

    private static function ctx(string $ctx): string
    {
        if (!in_array($ctx, self::CONTEXTS, true)) {
            throw new InvalidArgumentException('Unknown captcha context');
        }
        return $ctx;
    }

    private static function store(string $ctx, string $answer): void
    {
        $salt = bin2hex(random_bytes(8));
        $_SESSION['hc_captcha'][$ctx] = ['s' => $salt, 'h' => hash('sha256', $salt . '|' . self::norm($answer)), 't' => time()];
    }

    private static function norm(string $a): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $a));
    }

    /** New random answer for a form (stored in the session). */
    public static function issue(string $ctx): string
    {
        $ctx = self::ctx($ctx);
        $code = self::testCode();
        if ($code === '') {
            $code = '';
            for ($i = 0; $i < self::LEN; $i++) {
                $code .= self::CHARS[random_int(0, strlen(self::CHARS) - 1)];
            }
        }
        self::store($ctx, $code);
        return $code;
    }

    /** Check the answer of a form. Single use: the stored answer is removed whatever the result. */
    public static function verify(string $ctx, mixed $answer): bool
    {
        $ctx = self::ctx($ctx);
        if (!self::enabled()) {
            return true;
        }
        $c = $_SESSION['hc_captcha'][$ctx] ?? null;
        unset($_SESSION['hc_captcha'][$ctx]);
        if (!is_array($c) || !is_string($answer) || $answer === '' || strlen($answer) > 20 || time() - (int) $c['t'] > self::TTL) {
            return false;
        }
        return hash_equals((string) $c['h'], hash('sha256', $c['s'] . '|' . self::norm($answer)));
    }

    /** A bot filled in the hidden field. */
    public static function honeypotTripped(): bool
    {
        $v = $_POST[self::HONEYPOT] ?? '';
        return !is_string($v) || $v !== '';
    }

    /** Hidden honeypot field (always, also when the captcha is off). */
    public static function honeypot(): string
    {
        return '<div style="position:absolute;left:-9999px;top:auto;width:1px;height:1px;overflow:hidden" aria-hidden="true">'
            . '<label>Website <input type="text" name="' . self::HONEYPOT . '" value="" tabindex="-1" autocomplete="off"></label></div>';
    }

    /**
     * Form field: picture + refresh button + answer box (+ honeypot). $imageUrl = the captcha endpoint for this
     * session (captcha.php, or advertise/captcha.php for the advertiser portal).
     */
    public static function field(string $ctx, ?string $imageUrl = null, string $hint = ''): string
    {
        $ctx = self::ctx($ctx);
        if (!self::enabled()) {
            return self::honeypot();
        }
        $id = 'cap_' . $ctx;
        $label = '<label class="form-label" for="' . $id . '">' . e(__('Security check')) . '</label>';
        $input = '<input type="text" class="form-control form-control-lg" id="' . $id . '" name="captcha" required maxlength="10" autocomplete="off" autocapitalize="characters" spellcheck="false" inputmode="%s" placeholder="%s">';
        if (self::mode() === 'math') {
            $a = random_int(2, 9);
            $b = random_int(1, 9);
            self::store($ctx, (string) ($a + $b));
            return '<div class="mb-3 hc-captcha" data-captcha="' . e($ctx) . '">' . $label
                . '<div class="input-group"><span class="input-group-text">' . e(__('How much is :a + :b?', ['a' => $a, 'b' => $b])) . '</span>'
                . sprintf($input, 'numeric', '') . '</div>' . ($hint !== '' ? '<div class="form-text">' . e($hint) . '</div>' : '') . '</div>' . self::honeypot();
        }
        $src = ($imageUrl ?? base_url('captcha.php')) . '?c=' . rawurlencode($ctx);
        return '<div class="mb-3 hc-captcha" data-captcha="' . e($ctx) . '">' . $label
            . '<div class="d-flex align-items-center gap-2 mb-2">'
            . '<img src="' . e($src . '&r=' . bin2hex(random_bytes(4))) . '" data-src="' . e($src) . '" width="' . self::W . '" height="' . self::H . '" alt="' . e(__('Security code picture')) . '" class="rounded border" style="background:#fff" data-captcha-img>'
            . '<button type="button" class="btn btn-outline-secondary" data-captcha-refresh title="' . e(__('New picture')) . '" aria-label="' . e(__('New picture')) . '">↻</button></div>'
            . sprintf($input, 'text', e(__('Type the characters you see')))
            . ($hint !== '' ? '<div class="form-text">' . e($hint) . '</div>' : '')
            . '</div>' . self::honeypot()
            . '<script src="' . e(asset('js/captcha.js')) . '" defer></script>';
    }

    /** Send the picture for a context (issues a new answer). */
    public static function image(string $ctx): void
    {
        $ctx = self::ctx($ctx);
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('X-Robots-Tag: noindex');
        if (RateLimiter::hit('captcha_img:' . client_ip(), 120, 600) > 0) {
            http_response_code(429);
            header('Content-Type: text/plain');
            echo 'Too many requests';
            return;
        }
        $code = self::issue($ctx);
        if (self::mode() !== 'image') {
            http_response_code(404);
            return;
        }
        header('Content-Type: image/png');
        echo self::png($code);
    }

    /** PNG of the code: scaled, rotated built-in font glyphs on a noisy background. */
    public static function png(string $code): string
    {
        $w = self::W;
        $h = self::H;
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, random_int(236, 250), random_int(236, 250), random_int(236, 250)));
        for ($i = 0; $i < 6; $i++) { // background arcs
            $c = imagecolorallocate($im, random_int(150, 210), random_int(150, 210), random_int(150, 210));
            imagearc($im, random_int(0, $w), random_int(0, $h), random_int(40, 200), random_int(20, 90), random_int(0, 360), random_int(0, 360), $c);
        }
        $x = 8;
        $step = (int) (($w - 16) / strlen($code));
        foreach (str_split($code) as $ch) {
            $g = imagecreatetruecolor(10, 16);
            $bg = imagecolorallocatealpha($g, 255, 255, 255, 127);
            imagealphablending($g, false);
            imagefill($g, 0, 0, $bg);
            imagesavealpha($g, true);
            imagestring($g, 5, 1, 0, $ch, imagecolorallocate($g, random_int(10, 90), random_int(10, 90), random_int(60, 140)));
            $scale = random_int(26, 32) / 10;
            $gw = (int) (10 * $scale);
            $gh = (int) (16 * $scale);
            $big = imagecreatetruecolor($gw, $gh);
            imagealphablending($big, false);
            imagefill($big, 0, 0, imagecolorallocatealpha($big, 255, 255, 255, 127));
            imagesavealpha($big, true);
            imagecopyresampled($big, $g, 0, 0, 0, 0, $gw, $gh, 10, 16);
            $rot = imagerotate($big, random_int(-25, 25), imagecolorallocatealpha($big, 255, 255, 255, 127));
            imagealphablending($im, true);
            imagecopy($im, $rot, $x + random_int(-2, 3), max(0, (int) (($h - imagesy($rot)) / 2) + random_int(-5, 5)), 0, 0, imagesx($rot), imagesy($rot));
            imagedestroy($g);
            imagedestroy($big);
            imagedestroy($rot);
            $x += $step;
        }
        for ($i = 0; $i < 4; $i++) { // lines over the text
            imagesetthickness($im, random_int(1, 2));
            imageline($im, 0, random_int(0, $h), $w, random_int(0, $h), imagecolorallocate($im, random_int(60, 160), random_int(60, 160), random_int(60, 160)));
        }
        for ($i = 0; $i < 300; $i++) { // dots
            imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        ob_start();
        imagepng($im);
        imagedestroy($im);
        return (string) ob_get_clean();
    }

    /**
     * Log in needs the captcha? Not for staff accounts of a customer (manager, staff, reception and custom roles);
     * yes for owners ("super_admin"), platform admins, reseller / chain users and unknown names.
     */
    public static function loginNeedsCaptcha(string $login): bool
    {
        if (!self::enabled()) {
            return false;
        }
        $login = trim($login);
        if ($login === '') {
            return true;
        }
        $u = str_contains($login, '@')
            ? DB::one('SELECT hotel_id, role FROM users WHERE email = :e LIMIT 1', ['e' => $login])
            : DB::one('SELECT hotel_id, role FROM users WHERE username = :u LIMIT 1', ['u' => $login]);
        // Staff-level built-in roles only (custom roles keep their base level in users.role): platform admins,
        // resellers and chain admins can carry a hotel_id and still need the captcha.
        return !($u && $u['hotel_id'] !== null && in_array((string) $u['role'], ['manager', 'staff', 'reception'], true));
    }
}
