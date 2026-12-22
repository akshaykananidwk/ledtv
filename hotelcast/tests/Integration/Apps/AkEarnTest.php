<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 2.10.5 AK Earn partner connector (core/AkEarn.php): signed requests (HMAC-SHA256 of ts \n nonce \n body),
 * sign-up form = lead with the visitor's partner code, account created = signup with the stored code (also when
 * approved later), invoice created = order_created, first paid invoice = payment_success, later = renewal,
 * cancelled = cancel; plans synced as products; failures queued and retried; nothing is sent and nothing breaks
 * when not connected or when the master is down; Super Admin page never prints the secret; script tag + CSP on
 * public pages only when connected.
 */
final class AkEarnTest extends TestCase
{
    private const SECRET = 'test-secret-1234567890';
    private static string $url;
    private static array $calls = [];
    private static int $status = 200;

    public static function setUpBeforeClass(): void
    {
        TestEnv::resetDatabase();
        Tenant::set(1);
        $pw = Auth::hash('Passw0rd!');
        DB::insert('users', ['hotel_id' => null, 'username' => 'akroot', 'email' => 'akroot@platform.test', 'full_name' => 'Root', 'password_hash' => $pw, 'role' => 'platform_admin']);
        DB::insert('users', ['hotel_id' => 1, 'username' => 'akboss', 'email' => 'akboss@hotel.test', 'full_name' => 'Boss', 'password_hash' => $pw, 'role' => 'super_admin']);
        foreach (['DeviceHealthTask', 'AnalyticsTask'] as $t) {
            Settings::setPlatform('task_last_' . $t, (string) (time() + 86400));
        }
        Settings::flush();
        Mailer::$testHook = static fn (): bool => true;
        Settings::setPlatform('billing_tax_percent', '0');
        self::$url = TestEnv::startServer(HC_ROOT, __DIR__ . '/../../router.php', 2);
        TestEnv::writeConfig(HC_ROOT, self::$url);
    }

    public static function tearDownAfterClass(): void
    {
        Http::$mock = null;
        Mailer::$testHook = null;
        $_COOKIE = [];
    }

    protected function setUp(): void
    {
        self::$calls = [];
        self::$status = 200;
        Http::$mock = static function (string $m, string $url, array $h, ?string $body): array {
            $hd = [];
            foreach ($h as $line) {
                [$k, $v] = array_map('trim', explode(':', $line, 2));
                $hd[$k] = $v;
            }
            $j = json_decode((string) $body, true);
            self::$calls[] = ['url' => $url, 'h' => $hd, 'raw' => (string) $body, 'json' => $j];
            if (self::$status !== 200) {
                return ['status' => self::$status, 'body' => '{"status":"error","message":"down"}'];
            }
            if (str_ends_with($url, '/api/v1/ping')) {
                return ['status' => 200, 'body' => '{"status":"ok","message":"Connected to AK Earn master","site":"ledtv"}'];
            }
            if (str_ends_with($url, '/api/v1/products')) {
                return ['status' => 200, 'body' => json_encode(['status' => 'ok', 'synced' => count($j['products'] ?? []), 'errors' => []])];
            }
            return ['status' => 200, 'body' => json_encode(['status' => 'ok', 'results' => [['event_id' => $j['event_id'] ?? '', 'status' => 'processed', 'error' => null]]])];
        };
        $_COOKIE = [];
        Settings::flush();
    }

    private static function connect(): void
    {
        Settings::setPlatform('akearn_site_key', 'sk_ledtv01');
        Settings::setPlatform('akearn_site_secret', self::SECRET);
        Settings::setPlatform('akearn_share_contact', '1'); // 2.10.9: name / mobile only with this switch (off by default)
        Settings::flush();
    }

    private static function events(): array
    {
        return array_values(array_filter(array_map(static fn ($c) => $c['json'], self::$calls), static fn ($j) => isset($j['event_id'])));
    }

    public function test1NothingWhenNotConnected(): void
    {
        $this->assertFalse(AkEarn::enabled());
        $this->assertSame('', AkEarn::scriptTag());
        $hid = Hotels::create(['name' => 'Quiet Shop']);
        DB::query("UPDATE hotels SET contact_phone = '9876500001' WHERE id = :id", ['id' => $hid]);
        $iid = Billing::createInvoice($hid, '2026-11-01', '2026-11-30', null, 2, 100.0);
        Billing::markPaid($iid, 'cash');
        $this->assertSame([], self::$calls);
        $this->assertSame('paid', DB::value('SELECT status FROM invoices WHERE id = :id', ['id' => $iid]));
    }

    public function test2SignedRequestAndPing(): void
    {
        self::connect();
        $r = AkEarn::ping();
        $this->assertSame('ok', $r['status']);
        $c = self::$calls[0];
        $this->assertSame('https://earn.akdwk.in/api/v1/ping', $c['url']);
        $this->assertSame('sk_ledtv01', $c['h']['X-AK-Key']);
        $this->assertSame('sk_ledtv01', $c['json']['site_key']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $c['h']['X-AK-Nonce']);
        $this->assertLessThan(5, abs(time() - (int) $c['h']['X-AK-Timestamp']));
        $this->assertSame(hash_hmac('sha256', $c['h']['X-AK-Timestamp'] . "\n" . $c['h']['X-AK-Nonce'] . "\n" . $c['raw'], self::SECRET), $c['h']['X-AK-Signature']);
        $this->assertStringNotContainsString(self::SECRET, $c['raw']);
        $this->assertStringContainsString('data-site-key="sk_ledtv01"', AkEarn::scriptTag());
        $this->assertStringNotContainsString(self::SECRET, AkEarn::scriptTag());
        $this->assertSame(' https://earn.akdwk.in', AkEarn::cspSource());
    }

    public function test3SignupLeadAndAccount(): void
    {
        self::connect();
        foreach (['signup_enabled' => '1', 'signup_mode' => 'manual', 'trial_days' => '7'] as $k => $v) {
            Settings::setPlatform($k, $v);
        }
        Settings::flush();
        $_COOKIE = ['ak_ref' => 'akx7k2p', 'ak_vid' => str_repeat('ab', 16)];
        $data = ['hotel_name' => 'Ref Temple', 'city' => 'Dwarka', 'owner_name' => 'Ramesh', 'mobile' => '+91 98250 12345', 'email' => 'ramesh@temple.test',
            'tv_estimate' => 3, 'language' => 'gu', 'password' => 'TemplePass2026'];
        $r = Signup::register($data, '10.1.0.1', 'test');
        $this->assertSame('pending', $r['next']);
        $lead = self::events()[0];
        $this->assertSame('lead', $lead['type']);
        $this->assertSame('AKX7K2P', $lead['ref_code']);
        $this->assertSame('9825012345', $lead['customer_mobile']);
        $this->assertSame(str_repeat('ab', 16), $lead['meta']['visitor_id']);
        $this->assertSame('https://earn.akdwk.in/api/v1/events', self::$calls[0]['url']);

        // Approved later by the Super Admin (no referral cookie in that request): the stored code goes with signup.
        $_COOKIE = ['ak_ref' => 'ADMINCODE'];
        self::$calls = [];
        Signup::approve((int) $r['id'], null);
        $su = array_values(array_filter(self::events(), static fn ($e) => $e['type'] === 'signup'));
        $this->assertCount(1, $su);
        $this->assertSame('AKX7K2P', $su[0]['ref_code']);
        $this->assertSame('signup-9825012345', $su[0]['event_id']);
        $this->assertSame('ramesh@temple.test', $su[0]['meta']['email']);
        $_COOKIE = [];
    }

    public function test4InvoicesPaymentRenewalCancel(): void
    {
        self::connect();
        $pid = DB::insert('plans', ['name' => 'Temple Basic', 'price_per_tv_month' => 199, 'is_active' => 1, 'created_at' => now()]);
        $hid = Hotels::create(['name' => 'Pay Hotel', 'plan_id' => $pid]);
        DB::query("UPDATE hotels SET contact_name = 'Mina', contact_phone = '+91 99099 88776' WHERE id = :id", ['id' => $hid]);
        $_COOKIE = ['ak_ref' => 'ADMINCODE']; // admin's own browser: never used for invoices

        $i1 = Billing::createInvoice($hid, '2026-11-01', '2026-11-30', null, 2, 199.0);
        $num1 = (string) DB::value('SELECT number FROM invoices WHERE id = :id', ['id' => $i1]);
        $e = self::events();
        $this->assertSame('order_created', $e[0]['type']);
        $this->assertSame('order_created-' . $num1, $e[0]['event_id']);
        $this->assertSame($num1, $e[0]['order_id']);
        $this->assertEquals(398, $e[0]['amount']);
        $this->assertSame('plan-' . $pid, $e[0]['product_code']);
        $this->assertSame('9909988776', $e[0]['customer_mobile']);
        $this->assertSame('', $e[0]['ref_code']);

        self::$calls = [];
        Billing::markPaid($i1, 'UPI-1');
        $e = self::events();
        $this->assertCount(1, $e);
        $this->assertSame('payment_success', $e[0]['type']);
        $this->assertSame('payment_success-' . $num1, $e[0]['event_id']);
        // Marking it paid again sends nothing new.
        self::$calls = [];
        Billing::markPaid($i1, 'UPI-1');
        $this->assertSame([], self::events());

        $i2 = Billing::createInvoice($hid, '2026-12-01', '2026-12-31', null, 2, 199.0);
        self::$calls = [];
        Billing::markPaid($i2, 'UPI-2');
        $e = self::events();
        $this->assertSame('renewal', $e[0]['type']);

        $i3 = Billing::createInvoice($hid, '2027-01-01', '2027-01-31', null, 2, 199.0);
        self::$calls = [];
        Billing::cancel($i3);
        $e = self::events();
        $this->assertSame('cancel', $e[0]['type']);
        $this->assertSame((string) DB::value('SELECT number FROM invoices WHERE id = :id', ['id' => $i3]), $e[0]['order_id']);
        $this->assertArrayNotHasKey('amount', $e[0]);
        $_COOKIE = [];
    }

    public function test5QueueWhenMasterIsDown(): void
    {
        self::connect();
        Settings::setPlatform(AkEarn::QUEUE_KEY, '[]');
        Settings::flush();
        $hid = Hotels::create(['name' => 'Down Shop']);
        DB::query("UPDATE hotels SET contact_phone = '9876500002' WHERE id = :id", ['id' => $hid]);
        self::$status = 503;
        $iid = Billing::createInvoice($hid, '2026-11-01', '2026-11-30', null, 1, 500.0);
        Billing::markPaid($iid, 'cash'); // the user flow still works
        $this->assertSame('paid', DB::value('SELECT status FROM invoices WHERE id = :id', ['id' => $iid]));
        $this->assertCount(2, AkEarn::queue());
        $this->assertSame('queued', AkEarn::history()[0]['status']);
        // Validation errors (4xx) are not retried.
        self::$status = 422;
        AkEarn::trackLead('X', '9876500003', null, 'n');
        $this->assertCount(2, AkEarn::queue());

        self::$status = 200;
        self::$calls = [];
        $this->assertSame(['sent' => 2, 'left' => 0], (new AkEarnTask())->run());
        $this->assertSame(['order_created', 'payment_success'], array_column(self::events(), 'type'));
        $this->assertSame([], AkEarn::queue());
    }

    public function test6ProductsAndAdminPage(): void
    {
        self::connect();
        $p = AkEarn::products();
        $basic = array_values(array_filter($p, static fn ($x) => $x['name'] === 'Temple Basic'))[0];
        $this->assertEquals(199, $basic['price']);
        $this->assertSame('monthly', $basic['billing']);
        $this->assertSame('active', $basic['status']);
        $this->assertStringEndsWith('/signup.php', $basic['url']);
        $this->assertSame('ok', AkEarn::syncProducts()['status']);
        self::$calls = [];
        $this->assertSame('processed', AkEarn::testEvent()['results'][0]['status']);
        $ev = self::events()[0];
        $this->assertSame('visit', $ev['type']);
        $this->assertStringStartsWith('visit-test-', $ev['event_id']);
        $this->assertSame('', $ev['ref_code']);
        $this->assertArrayNotHasKey('customer_mobile', $ev);
        $this->assertArrayNotHasKey('amount', $ev);

        [$s] = (new AdminSession(self::$url, 'akboss'))->get('platform_akearn.php');
        $this->assertSame(403, $s);
        $root = new AdminSession(self::$url, 'akroot');
        [$s, , $html] = $root->get('platform_akearn.php');
        $this->assertSame(200, $s);
        $this->assertFalse(TestEnv::hasPhpError($html), $html);
        $this->assertStringNotContainsString(self::SECRET, $html);
        $this->assertStringContainsString('sk_ledtv01', $html);
        $this->assertStringContainsString('id="akLog"', $html);
        // Public pages carry the connector script (and the landing page CSP allows it).
        [, , $body, $head] = TestEnv::http('GET', self::$url . 'signup.php');
        $this->assertStringContainsString('https://earn.akdwk.in/connector/ak-connect.js', $body);
        $this->assertStringContainsString('data-ak-form', $body);
        $this->assertStringNotContainsString(self::SECRET, $body);
        [, , $body, $head] = TestEnv::http('GET', self::$url);
        $this->assertStringContainsString('data-site-key="sk_ledtv01"', $body);
        $this->assertMatchesRegularExpression("/script-src 'self' 'nonce-[^']+' https:\\/\\/earn\\.akdwk\\.in/", $head);

        // Settings: bad secret rejected, empty secret keeps the saved one, empty key disconnects.
        $root->post('platform_akearn.php', ['op' => 'settings', 'ak_url' => '', 'ak_key' => 'sk_ledtv01', 'ak_secret' => 'short']);
        Settings::flush();
        $this->assertSame(self::SECRET, AkEarn::config()['secret']);
        $root->post('platform_akearn.php', ['op' => 'settings', 'ak_url' => 'http://insecure.test', 'ak_key' => 'sk_ledtv01', 'ak_secret' => '']);
        Settings::flush();
        $this->assertSame('https://earn.akdwk.in', AkEarn::config()['url']);
        $root->post('platform_akearn.php', ['op' => 'settings', 'ak_url' => '', 'ak_key' => '', 'ak_secret' => '']);
        Settings::flush();
        $this->assertFalse(AkEarn::enabled());
        [, , $body] = TestEnv::http('GET', self::$url . 'signup.php');
        $this->assertStringNotContainsString('ak-connect.js', $body);
    }
}
