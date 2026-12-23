<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 2.10.7 Captcha (core/Captcha.php): single-use, case/space-insensitive answers that expire; PNG picture per form;
 * owners / platform admins / unknown names need it to log in, customer staff accounts do not; forgot password,
 * trial sign-up, "send a new code" and the advertiser portal need it; the hidden honeypot field stops bots; the
 * Super Admin can switch it off. In the sandbox the answer is fixed by config 'captcha_test'.
 */
final class CaptchaTest extends TestCase
{
    private const CODE = 'K7MP3';
    private static string $url;

    public static function setUpBeforeClass(): void
    {
        TestEnv::resetDatabase();
        Tenant::set(1);
        $pw = Auth::hash('Passw0rd!');
        DB::insert('users', ['hotel_id' => null, 'username' => 'caproot', 'email' => 'caproot@platform.test', 'full_name' => 'Root', 'password_hash' => $pw, 'role' => 'platform_admin']);
        DB::insert('users', ['hotel_id' => 1, 'username' => 'capowner', 'email' => 'capowner@hotel.test', 'full_name' => 'Owner', 'password_hash' => $pw, 'role' => 'super_admin']);
        DB::insert('users', ['hotel_id' => 1, 'username' => 'capstaff', 'email' => 'capstaff@hotel.test', 'full_name' => 'Staff', 'password_hash' => $pw, 'role' => 'staff']);
        DB::insert('users', ['hotel_id' => 1, 'username' => 'capplat', 'email' => 'capplat@platform.test', 'full_name' => 'Upgraded owner', 'password_hash' => $pw, 'role' => 'platform_admin']);
        DB::insert('users', ['hotel_id' => 1, 'username' => 'capdesk', 'email' => 'capdesk@hotel.test', 'full_name' => 'Desk', 'password_hash' => $pw, 'role' => 'reception']);
        foreach (['DeviceHealthTask', 'AnalyticsTask'] as $t) {
            Settings::setPlatform('task_last_' . $t, (string) (time() + 86400));
        }
        foreach (['signup_enabled' => '1', 'signup_mode' => 'manual', 'signup_min_seconds' => '0', 'platform_mkt_enabled' => '1', 'platform_mkt_verify_email' => '1'] as $k => $v) {
            Settings::setPlatform($k, $v);
        }
        Settings::flush();
        self::$url = TestEnv::startServer(HC_ROOT, __DIR__ . '/../../router.php', 2);
        TestEnv::writeConfig(HC_ROOT, self::$url, ['captcha_test' => self::CODE]);
        Config::load(HC_ROOT . '/config.php');
    }

    public static function tearDownAfterClass(): void
    {
        $_SESSION = [];
        TestEnv::writeConfig(HC_ROOT, self::$url);
        Config::load(HC_ROOT . '/config.php');
    }

    protected function setUp(): void
    {
        DB::query('DELETE FROM rate_limits');
        DB::query('DELETE FROM login_attempts');
        DB::query('UPDATE users SET failed_attempts = 0, locked_until = NULL');
        Settings::setPlatform('captcha_enabled', '1');
        Settings::setPlatform('captcha_policy', 'always'); // tests 1–6: the 2.10.7 behaviour; test 7: smart
        Settings::flush();
    }

    /** New browser: GET the page, return [jar, csrf, html]. */
    private static function open(string $path): array
    {
        $jar = (string) tempnam(sys_get_temp_dir(), 'cap');
        [, , $html] = TestEnv::http('GET', self::$url . $path, null, [], $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
        return [$jar, html_entity_decode($m[1] ?? ''), $html];
    }

    private static function picture(string $jar, string $endpoint, string $ctx): array
    {
        return TestEnv::http('GET', self::$url . $endpoint . '?c=' . $ctx . '&r=1', null, [], $jar);
    }

    private static function loggedIn(string $jar): bool
    {
        [$s, , , $head] = TestEnv::http('GET', self::$url . 'admin/profile.php', null, [], $jar);
        return $s === 200;
    }

    private static function login(string $user, ?string $captcha, bool $loadPicture = true): array
    {
        [$jar, $csrf, $html] = self::open('admin/login.php');
        if ($loadPicture) {
            self::picture($jar, 'captcha.php', 'login');
        }
        $form = ['_csrf' => $csrf, 'username' => $user, 'password' => 'Passw0rd!'] + ($captcha !== null ? ['captcha' => $captcha] : []);
        [$s, , $body] = TestEnv::http('POST', self::$url . 'admin/login.php', null, [], $jar, $form);
        return [$jar, $s, $body, $html];
    }

    public function test1AnswersAreSingleUseAndExpire(): void
    {
        $_SESSION = [];
        $this->assertTrue(Captcha::enabled());
        $this->assertSame(self::CODE, Captcha::issue('login'));
        $this->assertTrue(Captcha::verify('login', ' k7m p3 ')); // case and spaces do not matter
        $this->assertFalse(Captcha::verify('login', self::CODE)); // used
        Captcha::issue('login');
        $this->assertFalse(Captcha::verify('login', 'WRONG'));
        $this->assertFalse(Captcha::verify('login', self::CODE)); // a wrong try also uses the picture
        Captcha::issue('forgot');
        $this->assertFalse(Captcha::verify('login', self::CODE)); // per form
        $this->assertTrue(Captcha::verify('forgot', self::CODE));
        Captcha::issue('otp');
        $_SESSION['hc_captcha']['otp']['t'] = time() - Captcha::TTL - 1;
        $this->assertFalse(Captcha::verify('otp', self::CODE)); // expired
        Captcha::issue('otp');
        $this->assertFalse(Captcha::verify('otp', ['K7MP3']));
        $this->expectException(InvalidArgumentException::class);
        Captcha::issue('nope');
    }

    public function test2PictureAndWhoNeedsIt(): void
    {
        $png = Captcha::png('AB2XQ');
        $this->assertStringStartsWith("\x89PNG", $png);
        $this->assertSame([170, 56], array_slice(getimagesizefromstring($png), 0, 2));
        [$jar] = self::open('admin/login.php');
        [$s, , $body, $head] = self::picture($jar, 'captcha.php', 'login');
        $this->assertSame(200, $s);
        $this->assertStringContainsString('image/png', $head);
        $this->assertStringContainsString('no-store', $head);
        $this->assertStringStartsWith("\x89PNG", $body);
        [$s] = self::picture($jar, 'captcha.php', 'adv_login'); // advertiser contexts only on advertise/captcha.php
        $this->assertSame(404, $s);

        $this->assertTrue(Captcha::loginNeedsCaptcha('capowner'));
        $this->assertTrue(Captcha::loginNeedsCaptcha('caproot'));
        $this->assertTrue(Captcha::loginNeedsCaptcha('nobody-here'));
        $this->assertTrue(Captcha::loginNeedsCaptcha('capplat')); // platform admin with a hotel_id (upgraded install)
        $this->assertFalse(Captcha::loginNeedsCaptcha('capstaff'));
        $this->assertFalse(Captcha::loginNeedsCaptcha('CAPDESK@hotel.test'));
    }

    public function test3LogIn(): void
    {
        [$jar, $s, $body, $html] = self::login('capowner', null);
        $this->assertStringContainsString('data-captcha="login"', $html);
        $this->assertStringContainsString('name="' . Captcha::HONEYPOT . '"', $html);
        $this->assertStringContainsString('captcha.js', $html);
        $this->assertFalse(self::loggedIn($jar));
        $this->assertStringContainsString('security code is wrong', $body);
        // Wrong captcha: the password is not even checked (no failed attempt counted).
        [$jar] = self::login('capowner', 'XXXXX');
        $this->assertFalse(self::loggedIn($jar));
        $this->assertSame(0, (int) DB::value("SELECT failed_attempts FROM users WHERE username = 'capowner'"));
        // Right answer without loading the picture first: refused.
        [$jar] = self::login('capowner', self::CODE, false);
        $this->assertFalse(self::loggedIn($jar));
        [$jar] = self::login('capowner', strtolower(self::CODE));
        $this->assertTrue(self::loggedIn($jar));
        [$jar] = self::login('caproot', self::CODE);
        $this->assertTrue(self::loggedIn($jar));
        // Staff: no captcha needed.
        [$jar] = self::login('capstaff', null, false);
        $this->assertTrue(self::loggedIn($jar));
        [$jar] = self::login('capdesk@hotel.test', '', false);
        $this->assertTrue(self::loggedIn($jar));
        // Honeypot filled: refused even for staff.
        [$jar, $csrf] = self::open('admin/login.php');
        TestEnv::http('POST', self::$url . 'admin/login.php', null, [], $jar, ['_csrf' => $csrf, 'username' => 'capstaff', 'password' => 'Passw0rd!', Captcha::HONEYPOT => 'http://spam']);
        $this->assertFalse(self::loggedIn($jar));
        // Switched off by the Super Admin: owners log in without it, the field is gone.
        Settings::setPlatform('captcha_enabled', '0');
        Settings::flush();
        [$jar, , , $html] = self::login('capowner', null, false);
        $this->assertTrue(self::loggedIn($jar));
        $this->assertStringNotContainsString('data-captcha=', $html);
        $this->assertStringContainsString('name="' . Captcha::HONEYPOT . '"', $html);
    }

    public function test4ForgotPasswordAndSettingsTab(): void
    {
        $sent = static fn () => (int) DB::value('SELECT COUNT(*) FROM password_resets');
        $before = $sent();
        [$jar, $csrf] = self::open('admin/forgot_password.php');
        [, , $body] = TestEnv::http('POST', self::$url . 'admin/forgot_password.php', null, [], $jar, ['_csrf' => $csrf, 'login' => 'capowner']);
        $this->assertStringContainsString('security code is wrong', $body);
        $this->assertSame($before, $sent());
        self::picture($jar, 'captcha.php', 'forgot');
        [$s, , , $head] = TestEnv::http('POST', self::$url . 'admin/forgot_password.php', null, [], $jar, ['_csrf' => $csrf, 'login' => 'capowner', 'captcha' => self::CODE]);
        $this->assertSame(302, $s);
        $this->assertStringContainsString('sent=1', $head);
        $this->assertSame($before + 1, $sent());

        // Super Admin → Platform settings → Security.
        [$jar] = self::login('caproot', self::CODE);
        [, , $html] = TestEnv::http('GET', self::$url . 'admin/platform_settings.php?tab=security', null, [], $jar);
        $this->assertFalse(TestEnv::hasPhpError($html), $html);
        $this->assertStringContainsString('id="securityForm"', $html);
        preg_match('/name="csrf-token" content="([^"]+)"/', $html, $m);
        TestEnv::http('POST', self::$url . 'admin/platform_settings.php', null, [], $jar, ['_csrf' => html_entity_decode($m[1]), 'op' => 'security', 'tab' => 'security']);
        Settings::flush();
        $this->assertSame('0', (string) Settings::platform('captcha_enabled'));
        TestEnv::http('POST', self::$url . 'admin/platform_settings.php', null, [], $jar, ['_csrf' => html_entity_decode($m[1]), 'op' => 'security', 'tab' => 'security', 'captcha_enabled' => 1]);
        Settings::flush();
        $this->assertSame('1', (string) Settings::platform('captcha_enabled'));
        // Customers cannot change it.
        [$jar] = self::login('capstaff', null, false);
        [$s] = TestEnv::http('GET', self::$url . 'admin/platform_settings.php?tab=security', null, [], $jar);
        $this->assertSame(403, $s);
    }

    public function test5TrialSignupAndNewCode(): void
    {
        $form = static fn (string $csrf, string $ts, array $extra = []) => ['_csrf' => $csrf, 'op' => 'register', 'ts' => $ts, 'hotel_name' => 'Captcha Cafe', 'city' => 'Dwarka',
            'owner_name' => 'Asha', 'mobile' => '9825077771', 'email' => 'asha@capcafe.test', 'tv_estimate' => 2, 'language' => 'gu', 'password' => 'CafePass2026', 'accept_terms' => 1] + $extra;
        $count = static fn () => (int) DB::value("SELECT COUNT(*) FROM signups WHERE email = 'asha@capcafe.test'");
        [$jar, $csrf, $html] = self::open('signup.php');
        $this->assertStringContainsString('data-captcha="signup"', $html);
        preg_match('/name="ts" value="([^"]+)"/', $html, $t);
        [, , $body] = TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, $form($csrf, html_entity_decode($t[1])));
        $this->assertSame(0, $count());
        $this->assertStringContainsString('security code is wrong', $body);
        self::picture($jar, 'captcha.php', 'signup');
        [, , $html] = TestEnv::http('GET', self::$url . 'signup.php', null, [], $jar);
        preg_match('/name="ts" value="([^"]+)"/', $html, $t);
        self::picture($jar, 'captcha.php', 'signup');
        TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, $form($csrf, html_entity_decode($t[1]), ['captcha' => self::CODE]));
        $this->assertSame(1, $count());

        // "Send a new code" (OTP) needs the captcha too.
        Settings::setPlatform('signup_mode', 'otp');
        Settings::flush();
        DB::query("DELETE FROM signups WHERE email = 'asha@capcafe.test'");
        [$jar, $csrf, $html] = self::open('signup.php');
        preg_match('/name="ts" value="([^"]+)"/', $html, $t);
        self::picture($jar, 'captcha.php', 'signup');
        TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, $form($csrf, html_entity_decode($t[1]), ['captcha' => self::CODE]));
        $sid = (int) DB::value("SELECT id FROM signups WHERE email = 'asha@capcafe.test'");
        $this->assertGreaterThan(0, $sid);
        $hash = DB::value('SELECT otp_hash FROM signups WHERE id = :id', ['id' => $sid]);
        DB::query('UPDATE signups SET otp_expires_at = DATE_SUB(otp_expires_at, INTERVAL 2 MINUTE) WHERE id = :id', ['id' => $sid]); // allow a resend now
        [, , $html] = TestEnv::http('GET', self::$url . 'signup.php?step=verify', null, [], $jar);
        $this->assertStringContainsString('data-captcha="otp"', $html);
        [, , $body] = TestEnv::http('POST', self::$url . 'signup.php?step=verify', null, [], $jar, ['_csrf' => $csrf, 'op' => 'resend']);
        $this->assertStringContainsString('security code is wrong', $body);
        $this->assertSame($hash, DB::value('SELECT otp_hash FROM signups WHERE id = :id', ['id' => $sid]));
        self::picture($jar, 'captcha.php', 'otp');
        TestEnv::http('POST', self::$url . 'signup.php?step=verify', null, [], $jar, ['_csrf' => $csrf, 'op' => 'resend', 'captcha' => self::CODE]);
        $this->assertNotSame($hash, DB::value('SELECT otp_hash FROM signups WHERE id = :id', ['id' => $sid]));
        Settings::setPlatform('signup_mode', 'manual');
    }

    public function test6AdvertiserPortal(): void
    {
        $data = ['business_name' => 'Cap Sweets', 'contact_name' => 'Ramesh', 'mobile' => '9876543210', 'email' => 'cap@adv.test', 'city' => 'Dwarka',
            'password' => 'Sweets123', 'password2' => 'Sweets123', 'accept' => 1];
        $exists = static fn () => DB::value("SELECT id FROM mkt_advertisers WHERE email = 'cap@adv.test'");
        [$jar, $csrf, $html] = self::open('advertise/signup.php');
        $this->assertStringContainsString('data-captcha="adv_signup"', $html);
        $this->assertStringContainsString('advertise/captcha.php?c=adv_signup', $html);
        TestEnv::http('POST', self::$url . 'advertise/signup.php', null, [], $jar, ['_csrf' => $csrf] + $data);
        $this->assertNull($exists());
        [$s, , $png] = self::picture($jar, 'advertise/captcha.php', 'adv_signup');
        $this->assertSame(200, $s);
        $this->assertStringStartsWith("\x89PNG", $png);
        TestEnv::http('POST', self::$url . 'advertise/signup.php', null, [], $jar, ['_csrf' => $csrf, 'captcha' => self::CODE] + $data);
        $this->assertNotNull($exists());

        // Log in.
        [$jar, $csrf] = self::open('advertise/login.php');
        [, , , $head] = TestEnv::http('POST', self::$url . 'advertise/login.php', null, [], $jar, ['_csrf' => $csrf, 'email' => 'cap@adv.test', 'password' => 'Sweets123']);
        $this->assertStringNotContainsString('verify.php', $head);
        self::picture($jar, 'advertise/captcha.php', 'adv_login');
        [, , , $head] = TestEnv::http('POST', self::$url . 'advertise/login.php', null, [], $jar, ['_csrf' => $csrf, 'email' => 'cap@adv.test', 'password' => 'Sweets123', 'captcha' => self::CODE]);
        $this->assertStringContainsString('verify.php', $head);

        // New code on the verify page.
        DB::query('DELETE FROM rate_limits');
        $otp = static fn () => DB::value("SELECT otp_hash FROM mkt_advertisers WHERE email = 'cap@adv.test'");
        $h0 = $otp();
        [, , $html] = TestEnv::http('GET', self::$url . 'advertise/verify.php', null, [], $jar);
        $this->assertStringContainsString('data-captcha="adv_otp"', $html);
        preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
        $csrf = html_entity_decode($m[1]); // new session after log in
        TestEnv::http('POST', self::$url . 'advertise/verify.php', null, [], $jar, ['_csrf' => $csrf, 'op' => 'resend']);
        $this->assertSame($h0, $otp());
        self::picture($jar, 'advertise/captcha.php', 'adv_otp');
        TestEnv::http('POST', self::$url . 'advertise/verify.php', null, [], $jar, ['_csrf' => $csrf, 'op' => 'resend', 'captcha' => self::CODE]);
        $this->assertNotSame($h0, $otp());
    }

    /**
     * 2.11.0 Smart policy (default): normal visitors never see the picture on log in, forgot password, trial sign-up
     * and "send a new code"; it appears after 3 wrong log-ins, more than 3 codes / sign-ups / reset requests from one
     * network in the hour, or for a throw-away / machine-made address — and then it is really checked.
     */
    public function test7SmartPolicyOnlyWhenRisky(): void
    {
        Settings::setPlatform('captcha_policy', 'smart');
        Settings::flush();
        $this->assertSame('smart', Captcha::policy());

        // Log in: no picture, owners log in straight away.
        [$jar, , $body, $html] = self::login('capowner', null, false);
        $this->assertStringNotContainsString('data-captcha=', $html);
        $this->assertStringContainsString('name="' . Captcha::HONEYPOT . '"', $html, 'the hidden bot trap stays');
        $this->assertTrue(self::loggedIn($jar));
        // 3 wrong passwords from this network → the picture is shown and needed, also for the right password.
        DB::query('DELETE FROM login_attempts');
        for ($i = 0; $i < 3; $i++) {
            [$jar, $csrf] = self::open('admin/login.php');
            TestEnv::http('POST', self::$url . 'admin/login.php', null, [], $jar, ['_csrf' => $csrf, 'username' => 'capowner', 'password' => 'wrong-' . $i]);
        }
        DB::query('UPDATE users SET failed_attempts = 0, locked_until = NULL');
        [, , $html] = TestEnv::http('GET', self::$url . 'admin/login.php', null, [], $jar);
        $this->assertStringContainsString('data-captcha="login"', $html);
        [$jar, , $body] = self::login('capowner', null, false);
        $this->assertFalse(self::loggedIn($jar));
        $this->assertStringContainsString('Please complete the security check below.', $body);
        $this->assertStringContainsString('data-captcha="login"', $body);
        [$jar] = self::login('capowner', self::CODE);
        $this->assertTrue(self::loggedIn($jar));
        DB::query('DELETE FROM login_attempts');

        // Forgot password: the first 3 requests from a network without, the 4th with the picture.
        $sent = static fn () => (int) DB::value('SELECT COUNT(*) FROM password_resets');
        for ($i = 0; $i < 3; $i++) {
            [$jar, $csrf, $html] = self::open('admin/forgot_password.php');
            $this->assertStringNotContainsString('data-captcha=', $html);
            [$s] = TestEnv::http('POST', self::$url . 'admin/forgot_password.php', null, [], $jar, ['_csrf' => $csrf, 'login' => 'cap-nobody-' . $i]);
            $this->assertSame(302, $s);
        }
        [$jar, $csrf, $html] = self::open('admin/forgot_password.php');
        $this->assertStringContainsString('data-captcha="forgot"', $html);
        $before = $sent();
        [$s, , $body] = TestEnv::http('POST', self::$url . 'admin/forgot_password.php', null, [], $jar, ['_csrf' => $csrf, 'login' => 'capowner']);
        $this->assertSame(200, $s);
        $this->assertSame($before, $sent());
        self::picture($jar, 'captcha.php', 'forgot');
        [$s] = TestEnv::http('POST', self::$url . 'admin/forgot_password.php', null, [], $jar, ['_csrf' => $csrf, 'login' => 'capowner', 'captcha' => self::CODE]);
        $this->assertSame(302, $s);
        $this->assertSame($before + 1, $sent());
        DB::query('DELETE FROM rate_limits');

        // Trial sign-up (OTP mode): a normal address goes through without the picture.
        Settings::setPlatform('signup_mode', 'otp');
        Settings::flush();
        $form = static fn (string $csrf, string $ts, string $email, array $extra = []) => ['_csrf' => $csrf, 'op' => 'register', 'ts' => $ts, 'hotel_name' => 'Smart Cafe', 'city' => 'Dwarka',
            'owner_name' => 'Asha', 'mobile' => '9825077772', 'email' => $email, 'tv_estimate' => 2, 'language' => 'gu', 'password' => 'CafePass2026', 'accept_terms' => 1] + $extra;
        $count = static fn (string $email) => (int) DB::value('SELECT COUNT(*) FROM signups WHERE email = :e', ['e' => $email]);
        [$jar, $csrf, $html] = self::open('signup.php');
        $this->assertStringNotContainsString('data-captcha=', $html);
        $this->assertStringContainsString('name="' . Captcha::HONEYPOT . '"', $html);
        preg_match('/name="ts" value="([^"]+)"/', $html, $t);
        [$s, , , $head] = TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, $form($csrf, html_entity_decode($t[1]), 'asha.patel@smartcafe.test'));
        $this->assertSame(302, $s);
        $this->assertStringContainsString('step=verify', $head);
        $this->assertSame(1, $count('asha.patel@smartcafe.test'));
        // "Send a new code" without the picture while this network asked for at most 3 codes.
        $sid = (int) DB::value("SELECT id FROM signups WHERE email = 'asha.patel@smartcafe.test'");
        [, , $html] = TestEnv::http('GET', self::$url . 'signup.php?step=verify', null, [], $jar);
        $this->assertStringNotContainsString('data-captcha=', $html);
        foreach ([2, 3] as $n) {
            DB::query('UPDATE signups SET otp_expires_at = DATE_SUB(otp_expires_at, INTERVAL 2 MINUTE) WHERE id = :id', ['id' => $sid]);
            TestEnv::http('POST', self::$url . 'signup.php?step=verify', null, [], $jar, ['_csrf' => $csrf, 'op' => 'resend']);
            $this->assertSame($n, (int) DB::value('SELECT otp_sends FROM signups WHERE id = :id', ['id' => $sid]));
        }
        // 3 codes from this network now: the next sign-up (4th code) needs the picture.
        $this->assertSame(3, Captcha::events('otp', '127.0.0.1'));
        [$jar, $csrf, $html] = self::open('signup.php');
        $this->assertStringContainsString('data-captcha="signup"', $html);
        preg_match('/name="ts" value="([^"]+)"/', $html, $t);
        [, , $body] = TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, $form($csrf, html_entity_decode($t[1]), 'second@smartcafe.test'));
        $this->assertSame(0, $count('second@smartcafe.test'));
        $this->assertStringContainsString('Please complete the security check below.', $body);
        DB::query('DELETE FROM rate_limits');

        // Throw-away or machine-made address: the form comes back with the picture, nothing is stored or sent.
        foreach (['bot@mailinator.com', 'xkqzvbnmtr@gmail.com'] as $bad) {
            [$jar, $csrf, $html] = self::open('signup.php');
            $this->assertStringNotContainsString('data-captcha=', $html);
            preg_match('/name="ts" value="([^"]+)"/', $html, $t);
            [$s, , $body] = TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, $form($csrf, html_entity_decode($t[1]), $bad));
            $this->assertSame(0, $count($bad), $bad);
            $this->assertStringContainsString('data-captcha="signup"', $body, $bad);
            $this->assertStringContainsString('Please complete the security check below.', $body);
            // Answered: accepted.
            preg_match('/name="ts" value="([^"]+)"/', $body, $t);
            self::picture($jar, 'captcha.php', 'signup');
            [, , $body] = TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, $form($csrf, html_entity_decode($t[1]), $bad, ['captcha' => self::CODE]));
            if (str_ends_with($bad, 'mailinator.com')) { // past the picture, the sign-up itself refuses throw-away mailboxes
                $this->assertSame(0, $count($bad));
                $this->assertStringContainsString('temporary email addresses are not accepted', $body);
            } else {
                $this->assertSame(1, $count($bad), $bad);
            }
        }
        $this->assertFalse(Captcha::suspiciousEmail('akshay.kanani@gmail.com'));
        $this->assertFalse(Captcha::suspiciousEmail('rahul.sharma9876543210@gmail.com'));
        $this->assertFalse(Captcha::suspiciousEmail('shreeji.hotels2024@rediffmail.com'));
        $this->assertTrue(Captcha::suspiciousEmail('a8f3k2m9x7q1b5z4@gmail.com'));
        $this->assertTrue(Captcha::suspiciousEmail('x@sub.yopmail.com'));
        Settings::setPlatform('signup_mode', 'manual');
        Settings::flush();
    }
}
