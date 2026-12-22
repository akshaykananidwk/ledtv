<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 2.10.9 Ad tracking (core/AdTracking.php): GA4 / Meta Pixel / Google Ads off while empty; browser tags only through
 * ads.js after consent; utm_* / gclid / fbclid saved at sign-up, copied to the customer and every invoice, shown to
 * the Super Admin only; plan payment sent from the server once per invoice number in INR (also after unpaid → paid),
 * retried when it fails; no name, phone, e-mail or guest data in any event (ad platforms and AK Earn).
 */
final class AdTrackingTest extends TestCase
{
    private const GA4_SECRET = 'ga4-SECRET-abcdef123';
    private const META_TOKEN = 'EAAG-meta-TOKEN-xyz987';
    private static string $url;
    private static array $calls = [];
    private static int $status = 204;
    private static array $jars = [];

    public static function setUpBeforeClass(): void
    {
        TestEnv::resetDatabase();
        Tenant::set(1);
        $pw = Auth::hash('Passw0rd!');
        DB::insert('users', ['hotel_id' => null, 'username' => 'adroot', 'email' => 'adroot@platform.test', 'full_name' => 'Root', 'password_hash' => $pw, 'role' => 'platform_admin']);
        DB::insert('users', ['hotel_id' => 1, 'username' => 'adboss', 'email' => 'adboss@hotel.test', 'full_name' => 'Boss', 'password_hash' => $pw, 'role' => 'super_admin']);
        foreach (['DeviceHealthTask', 'AnalyticsTask'] as $t) {
            Settings::setPlatform('task_last_' . $t, (string) (time() + 86400));
        }
        foreach (['billing_tax_percent' => '18', 'signup_enabled' => '1', 'signup_mode' => 'auto', 'signup_min_seconds' => '0', 'signup_captcha' => '0', 'invoice_auto_generate' => '0'] as $k => $v) {
            Settings::setPlatform($k, $v);
        }
        Settings::flush();
        Mailer::$testHook = static fn (): bool => true;
        self::$url = TestEnv::startServer(HC_ROOT, __DIR__ . '/../../router.php', 3);
        // The test server never calls the real AK Earn / Google / Meta.
        $mock = (string) tempnam(sys_get_temp_dir(), 'admock');
        file_put_contents($mock, json_encode(['https://' => ['status' => 200, 'body' => '{"status":"ok","message":"mocked","results":[]}']]));
        self::$jars[] = $mock;
        TestEnv::writeConfig(HC_ROOT, self::$url, ['http_mock_file' => $mock]);
    }

    public static function tearDownAfterClass(): void
    {
        Http::$mock = null;
        Mailer::$testHook = null;
        $_COOKIE = $_GET = [];
        foreach (['ads_ga4_id', 'ads_ga4_secret', 'ads_meta_pixel', 'ads_meta_token', 'ads_gads_id', 'ads_gads_label', 'akearn_site_key', 'akearn_site_secret'] as $k) {
            Settings::setPlatform($k, '');
        }
        Settings::flush();
        foreach (self::$jars as $j) {
            @unlink($j);
        }
    }

    protected function setUp(): void
    {
        self::$calls = [];
        self::$status = 204;
        Http::$mock = static function (string $m, string $url, array $h, ?string $body): array {
            self::$calls[] = ['url' => $url, 'raw' => (string) $body, 'json' => json_decode((string) $body, true)];
            if (str_contains($url, 'earn.akdwk.in')) {
                $j = json_decode((string) $body, true);
                return ['status' => 200, 'body' => json_encode(['status' => 'ok', 'results' => [['event_id' => $j['event_id'] ?? '', 'status' => 'processed', 'error' => null]]])];
            }
            if (self::$status >= 400) {
                return ['status' => self::$status, 'body' => '{"error":{"message":"Invalid OAuth access token ' . self::META_TOKEN . '"}}'];
            }
            return ['status' => self::$status, 'body' => str_contains($url, 'facebook') ? '{"events_received":1}' : ''];
        };
        $_COOKIE = $_GET = [];
        DB::query('DELETE FROM rate_limits');
        Settings::flush();
    }

    private static function configure(): void
    {
        $e = AdTracking::saveConfig(['ga4_id' => 'g-TEST12345', 'ga4_secret' => self::GA4_SECRET, 'meta_pixel' => '123456789012345',
            'meta_token' => self::META_TOKEN, 'gads_id' => 'AW-987654321', 'gads_label' => 'AbC-D_efG12']);
        self::assertSame([], $e);
    }

    private static function jar(): string
    {
        return self::$jars[] = (string) tempnam(sys_get_temp_dir(), 'ads');
    }

    /** Put browser cookies into a curl cookie jar (a Cookie: header would be dropped next to the jar's own). */
    private static function addCookies(string $jar, array $cookies): void
    {
        $host = (string) parse_url(self::$url, PHP_URL_HOST);
        foreach ($cookies as $k => $v) {
            file_put_contents($jar, "$host\tFALSE\t/\tFALSE\t0\t$k\t$v\n", FILE_APPEND);
        }
    }

    private static function adCalls(): array
    {
        return array_values(array_filter(self::$calls, static fn ($c) => !str_contains($c['url'], 'earn.akdwk.in')));
    }

    private static function cfgOf(string $html): ?array
    {
        if (!preg_match('#<script type="application/json" id="hc-ads-cfg">(.*?)</script>#s', $html, $m)) {
            return null;
        }
        return json_decode($m[1], true);
    }

    /** Hotel with contact details (that must never be sent) and the given ad data. */
    private static function hotel(string $name, ?array $client): int
    {
        $hid = Hotels::create(['name' => $name, 'plan_id' => (int) DB::value("SELECT id FROM plans WHERE name = 'Basic'")]);
        DB::update('hotels', ['contact_name' => 'Ramesh Patel', 'contact_phone' => '+91 98250 12345', 'contact_email' => 'ramesh@private.test',
            'ad_client' => $client === null ? null : json_encode($client), 'utm_source' => 'google', 'gclid' => 'Cj0KCQiA-test_1'], 'id = :id', ['id' => $hid]);
        return $hid;
    }

    private static function assertNoPersonalData(string $raw, string $hotelName = ''): void
    {
        foreach (array_filter(['Ramesh', 'Patel', '9825012345', '98250', 'ramesh@private.test', '@', $hotelName]) as $pii) {
            self::assertStringNotContainsString($pii, $raw, 'personal data sent: ' . $pii);
        }
    }

    public function test1OffWhileEmpty(): void
    {
        $this->assertFalse(AdTracking::browserEnabled());
        $this->assertSame([], AdTracking::serverChannels());
        foreach (['', 'for/temples', 'signup.php'] as $p) {
            [$s, , $html, $head] = TestEnv::http('GET', self::$url . $p);
            $this->assertSame(200, $s, $p);
            $this->assertNull(self::cfgOf($html), $p);
            $this->assertStringNotContainsString('ads.js', $html);
            $this->assertStringNotContainsString('googletagmanager', $head . $html);
            $this->assertStringNotContainsString('facebook', $head . $html);
        }
        $hid = self::hotel('Quiet Hotel', ['consent' => 1, 'ga_cid' => '1.2']);
        $iid = Billing::createInvoice($hid, '2026-11-01', '2026-11-30', null, 2, 99.0);
        Billing::markPaid($iid, 'cash');
        $this->assertSame([], self::adCalls());
        $this->assertSame(0, (int) DB::value('SELECT COUNT(*) FROM ad_conversions'));
    }

    public function test2AdminSettingsPage(): void
    {
        $root = new AdminSession(self::$url, 'adroot');
        [$s, , $html] = $root->get('platform_ads.php');
        $this->assertSame(200, $s);
        $this->assertStringContainsString('name="ga4_id"', $html);
        [$s] = (new AdminSession(self::$url, 'adboss'))->get('platform_ads.php');
        $this->assertSame(403, $s);

        // Invalid values are refused and nothing is saved.
        foreach ([['ga4_id' => 'UA-1234'], ['meta_pixel' => 'abc'], ['gads_id' => 'AW-123456789'], ['gads_id' => 'GT-1', 'gads_label' => 'x y']] as $bad) {
            $root->post('platform_ads.php', ['op' => 'settings'] + $bad);
            Settings::flush();
            $this->assertFalse(AdTracking::browserEnabled(), json_encode($bad));
        }
        $root->post('platform_ads.php', ['op' => 'settings', 'ga4_id' => 'G-ABC12345', 'ga4_secret' => self::GA4_SECRET, 'meta_pixel' => '123456789012345',
            'meta_token' => self::META_TOKEN, 'gads_id' => 'AW-987654321', 'gads_label' => 'AbC-D_efG12']);
        Settings::flush();
        $c = AdTracking::config();
        $this->assertSame(['G-ABC12345', self::GA4_SECRET, '123456789012345', self::META_TOKEN, 'AW-987654321', 'AbC-D_efG12'],
            [$c['ga4_id'], $c['ga4_secret'], $c['meta_pixel'], $c['meta_token'], $c['gads_id'], $c['gads_label']]);
        [, , $html] = $root->get('platform_ads.php');
        $this->assertStringNotContainsString(self::GA4_SECRET, $html);
        $this->assertStringNotContainsString(self::META_TOKEN, $html);
        $this->assertStringContainsString('saved — leave empty to keep', $html);
        // Empty secret keeps it; "remove" clears it; an empty ID switches the platform off.
        $root->post('platform_ads.php', ['op' => 'settings', 'ga4_id' => 'G-ABC12345', 'meta_pixel' => '123456789012345', 'clear_meta_token' => '1', 'gads_id' => '', 'gads_label' => '']);
        Settings::flush();
        $c = AdTracking::config();
        $this->assertSame(self::GA4_SECRET, $c['ga4_secret']);
        $this->assertSame('', $c['meta_token']);
        $this->assertFalse(AdTracking::gads());
        $this->assertSame(['ga4'], AdTracking::serverChannels());
        $root->post('platform_ads.php', ['op' => 'settings', 'ga4_id' => '', 'meta_pixel' => '']);
        Settings::flush();
        $this->assertFalse(AdTracking::browserEnabled());
        $this->assertSame('', AdTracking::config()['ga4_secret'], 'no ID = secret removed too');
    }

    public function test3BrowserTagsOnlyThroughConsentLoader(): void
    {
        self::configure();
        foreach (['', 'for/clinics?lang=gu', 'signup.php'] as $p) {
            [$s, , $html, $head] = TestEnv::http('GET', self::$url . $p);
            $this->assertSame(200, $s, $p);
            $cfg = self::cfgOf($html);
            $this->assertNotNull($cfg, $p);
            $this->assertSame(['G-TEST12345', '123456789012345', 'AW-987654321', 'AbC-D_efG12', ''], [$cfg['ga4'], $cfg['meta'], $cfg['gads'], $cfg['gadsLabel'], $cfg['consent']]);
            $this->assertSame([], $cfg['events']);
            $this->assertStringContainsString('assets/js/ads.js', $html);
            // No Google / Meta script in the page itself: only ads.js loads them, after "Accept".
            $this->assertDoesNotMatchRegularExpression('#<script[^>]+src="https://(www\.googletagmanager|connect\.facebook)#', $html);
            $this->assertStringNotContainsString(self::GA4_SECRET, $html);
            $this->assertStringNotContainsString(self::META_TOKEN, $html);
            if ($p !== 'signup.php') { // strict CSP pages allow the tags
                $this->assertMatchesRegularExpression("#Content-Security-Policy: [^\r\n]*script-src [^;]*https://www\.googletagmanager\.com[^;]*https://connect\.facebook\.net#", $head);
                $this->assertStringContainsString('data-hc-consent-open', $html, 'cookie settings link in the footer');
            }
        }
        $this->assertStringContainsString('Google અને Meta', (string) json_encode(self::cfgOf(TestEnv::http('GET', self::$url . 'for/clinics?lang=gu')[2])['text'], JSON_UNESCAPED_UNICODE));
        [, , $html] = TestEnv::http('GET', self::$url, null, ['Cookie: hc_consent=all']);
        $this->assertSame('all', self::cfgOf($html)['consent']);

        $js = (string) file_get_contents(HC_ROOT . '/assets/js/ads.js');
        $this->assertStringContainsString("'set', 'autoConfig', false", $js, 'Meta must not read page fields');
        $this->assertStringContainsString('allow_enhanced_conversions: false', $js, 'Google Ads must not read e-mail / phone');
        $this->assertStringContainsString("if (cfg.consent === 'all') load();", $js);
        $this->assertStringNotContainsString('.value', $js, 'never reads form values');
    }

    public function test4SourceSavedAtSignupCopiedAndShown(): void
    {
        self::configure();
        $jar = self::jar();
        [$s, , , $head] = TestEnv::http('GET', self::$url . '?utm_source=google&utm_medium=cpc&utm_campaign=diwali%3Cb%3E&gclid=Cj0KCQiA-abc_123', null, [], $jar);
        $this->assertSame(200, $s);
        $this->assertMatchesRegularExpression('/Set-Cookie: hc_src=/i', $head);
        // A later page without parameters keeps the saved source; the sign-up form takes it.
        self::addCookies($jar, ['hc_consent' => 'all', '_ga' => 'GA1.1.111111.222222', '_fbp' => 'fb.1.1700000000000.333333']);
        [, , $html] = TestEnv::http('GET', self::$url . 'signup.php', null, [], $jar);
        preg_match('/name="_csrf" value="([^"]+)"/', $html, $c);
        preg_match('/name="ts" value="([^"]+)"/', $html, $ts);
        [$s, , , $head] = TestEnv::http('POST', self::$url . 'signup.php', null, [], $jar, [
            '_csrf' => html_entity_decode($c[1]), 'op' => 'register', 'ts' => html_entity_decode($ts[1]), 'website' => '',
            'hotel_name' => 'Ad Click Hotel', 'city' => 'Dwarka', 'owner_name' => 'Suresh Private', 'mobile' => '+91 98765 43210',
            'email' => 'suresh@private.test', 'tv_estimate' => '4', 'language' => 'en', 'password' => 'AdClick2026pass', 'accept_terms' => '1',
        ]);
        $this->assertSame(302, $s);
        $this->assertStringContainsString('getting_started.php', $head);
        $sg = DB::one("SELECT * FROM signups WHERE email = 'suresh@private.test'");
        $this->assertSame(['google', 'cpc', 'diwalib', 'Cj0KCQiA-abc_123', null], [$sg['utm_source'], $sg['utm_medium'], $sg['utm_campaign'], $sg['gclid'], $sg['fbclid']]);
        $this->assertSame(['consent' => 1, 'ga_cid' => '111111.222222', 'fbp' => 'fb.1.1700000000000.333333'], json_decode((string) $sg['ad_client'], true));
        $h = DB::one('SELECT * FROM hotels WHERE id = :id', ['id' => $sg['hotel_id']]);
        $this->assertSame(['google', 'cpc', 'diwalib', 'Cj0KCQiA-abc_123', null], [$h['utm_source'], $h['utm_medium'], $h['utm_campaign'], $h['gclid'], $h['fbclid']]);
        $this->assertSame($sg['ad_client'], $h['ad_client']);

        // The panel page after the sign-up sends the queued sign_up event once (no personal data in it).
        [, , $html] = TestEnv::http('GET', self::$url . 'admin/getting_started.php?welcome=1', null, [], $jar);
        $cfg = self::cfgOf($html);
        $this->assertNotNull($cfg);
        $this->assertSame([['e' => 'sign_up', 'p' => ['method' => 'trial_form']]], $cfg['events']);
        self::assertNoPersonalData((string) json_encode($cfg), 'Ad Click Hotel');
        [, , $html] = TestEnv::http('GET', self::$url . 'admin/getting_started.php', null, [], $jar);
        $this->assertNull(self::cfgOf($html), 'once only, and no tags in the panel otherwise');

        // Copied to every invoice of the customer.
        $iid = Billing::createInvoice((int) $sg['hotel_id'], '2026-12-01', '2026-12-31', null, 4, 99.0);
        $inv = DB::one('SELECT * FROM invoices WHERE id = :id', ['id' => $iid]);
        $this->assertSame(['google', 'cpc', 'diwalib', 'Cj0KCQiA-abc_123', null], [$inv['utm_source'], $inv['utm_medium'], $inv['utm_campaign'], $inv['gclid'], $inv['fbclid']]);

        // Shown to the Super Admin (customer page, sign-ups list, invoice) — not on the customer's own invoice.
        $root = new AdminSession(self::$url, 'adroot');
        [, , $html] = $root->get('platform_customer.php?id=' . $sg['hotel_id']);
        $this->assertStringContainsString('Ad source (at sign-up)', $html);
        $this->assertStringContainsString('Cj0KCQiA-abc_123', $html);
        [, , $html] = $root->get('platform_signups.php');
        $this->assertStringContainsString('google / cpc / diwalib · gclid', $html);
        [, , $html] = $root->get('invoice.php?id=' . $iid);
        $this->assertStringContainsString('Cj0KCQiA-abc_123', $html);
        [, , $html] = $root->get('invoice.php?id=' . $iid . '&print=1');
        $this->assertStringNotContainsString('Cj0KCQiA-abc_123', $html, 'not on the printed invoice');
        [$s, , $html] = TestEnv::http('GET', self::$url . 'admin/invoice.php?id=' . $iid, null, [], $jar);
        $this->assertSame(200, $s);
        $this->assertStringNotContainsString('Cj0KCQiA-abc_123', $html, 'the customer does not see it');

        // fbclid of a Meta ad click: kept, and _fbc is built from it when the visitor accepted cookies.
        $_GET = ['fbclid' => 'IwAR0abc-DEF_ghi', 'utm_source' => 'facebook'];
        $_COOKIE = ['hc_consent' => 'all'];
        $cols = AdTracking::signupColumns();
        $this->assertSame('IwAR0abc-DEF_ghi', $cols['fbclid']);
        $this->assertNull($cols['gclid'], 'last click replaces the whole source');
        $this->assertMatchesRegularExpression('/^fb\.1\.\d{13}\.IwAR0abc-DEF_ghi$/', json_decode($cols['ad_client'], true)['fbc']);
        $_COOKIE = ['hc_consent' => 'necessary', '_ga' => 'GA1.1.5.6'];
        $this->assertSame(['consent' => 0], json_decode(AdTracking::signupColumns()['ad_client'], true), 'no browser ids without consent');
        $_GET = $_COOKIE = [];
    }

    public function test5PlanPaymentOncePerInvoiceNumber(): void
    {
        self::configure();
        $hid = self::hotel('Secret Name Hotel', ['consent' => 1, 'ga_cid' => '111.222', 'fbp' => 'fb.1.1700000000000.333', 'fbc' => 'fb.1.1700000000000.IwAR0x']);
        $iid = Billing::createInvoice($hid, '2026-12-01', '2026-12-31', null, 3, 99.0);
        $inv = DB::one('SELECT * FROM invoices WHERE id = :id', ['id' => $iid]);
        $this->assertSame([], self::adCalls(), 'nothing before the payment');
        Billing::markPaid($iid, 'UPI-99');
        $calls = self::adCalls();
        $this->assertCount(2, $calls);
        [$ga, $meta] = str_contains($calls[0]['url'], 'google') ? $calls : array_reverse($calls);

        $this->assertSame('https://www.google-analytics.com/mp/collect?measurement_id=G-TEST12345&api_secret=' . self::GA4_SECRET, $ga['url']);
        $this->assertSame('111.222', $ga['json']['client_id']);
        $ev = $ga['json']['events'][0];
        $this->assertSame('purchase', $ev['name']);
        $this->assertSame($inv['number'], $ev['params']['transaction_id']);
        $this->assertEquals(297, $ev['params']['value']); // 3 × 99 before GST (the invoice total is 350.46 with 18 %)
        $this->assertEquals(350.46, (float) $inv['total']);
        $this->assertSame('INR', $ev['params']['currency']);
        $this->assertArrayNotHasKey('tax', $ev['params']);
        $this->assertSame(3, $ev['params']['items'][0]['quantity']);

        $this->assertSame('https://graph.facebook.com/123456789012345/events?access_token=' . self::META_TOKEN, $meta['url']);
        $d = $meta['json']['data'][0];
        $this->assertSame(['Purchase', 'purchase-' . $inv['number'], 'system_generated'], [$d['event_name'], $d['event_id'], $d['action_source']]);
        $this->assertEquals(297, $d['custom_data']['value']);
        $this->assertEquals(297, DB::value("SELECT value FROM ad_conversions WHERE channel = 'meta' AND ref = :r", ['r' => $inv['number']]));
        $this->assertSame('INR', $d['custom_data']['currency']);
        $this->assertSame('fb.1.1700000000000.333', $d['user_data']['fbp']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $d['user_data']['external_id'][0]);
        $this->assertSame(['external_id', 'fbp', 'fbc'], array_keys($d['user_data']), 'no e-mail / phone / name keys');
        foreach ($calls as $c) {
            self::assertNoPersonalData($c['raw'], 'Secret Name Hotel');
            $this->assertStringNotContainsString((string) $hid . '"', $c['raw']);
        }
        $this->assertSame(2, (int) DB::value("SELECT COUNT(*) FROM ad_conversions WHERE ref = :r AND status = 'sent'", ['r' => $inv['number']]));

        // Paid again, and unpaid → paid again: never a second purchase for this invoice number.
        self::$calls = [];
        Billing::markPaid($iid, 'UPI-99');
        DB::query("UPDATE invoices SET status = 'unpaid', paid_at = NULL WHERE id = :id", ['id' => $iid]);
        Billing::markPaid($iid, 'UPI-100');
        DB::query("UPDATE invoices SET status = 'unpaid', paid_at = NULL WHERE id = :id", ['id' => $iid]);
        Billing::markPaid($iid, 'UPI-101');
        AdTracking::retry();
        $this->assertSame([], self::adCalls());
        $this->assertSame(2, (int) DB::value('SELECT COUNT(*) FROM ad_conversions WHERE ref = :r', ['r' => $inv['number']]));

        // Platform down: stored as failed (the token in the error text is masked), retried by the task.
        self::$status = 500;
        $i2 = Billing::createInvoice($hid, '2027-01-01', '2027-01-31', null, 1, 99.0);
        Billing::markPaid($i2, 'cash');
        $n2 = (string) DB::value('SELECT number FROM invoices WHERE id = :id', ['id' => $i2]);
        $rows = DB::all('SELECT channel, status, attempts, last_error FROM ad_conversions WHERE ref = :r ORDER BY channel', ['r' => $n2]);
        $this->assertSame(['failed', 'failed'], array_column($rows, 'status'));
        foreach ($rows as $r) {
            $this->assertStringNotContainsString(self::META_TOKEN, (string) $r['last_error']);
        }
        self::$status = 204;
        self::$calls = [];
        $this->assertSame(['sent' => 2], (new AdTrackingTask())->run());
        $this->assertCount(2, self::adCalls());
        $this->assertSame(['sent', 'sent'], array_column(DB::all('SELECT status FROM ad_conversions WHERE ref = :r', ['r' => $n2]), 'status'));
        self::$calls = [];
        $this->assertSame(['sent' => 0], (new AdTrackingTask())->run());
        $this->assertSame([], self::adCalls());

        // Customer who did not accept cookies (or whose consent is unknown, e.g. created by hand): nothing is sent
        // to GA4 or Meta, now or later by the retry task.
        foreach ([['No Consent Hotel', ['consent' => 0]], ['Manual Hotel', null]] as [$name, $client]) {
            $h2 = self::hotel($name, $client);
            $i3 = Billing::createInvoice($h2, '2026-12-01', '2026-12-31', null, 1, 249.0);
            self::$calls = [];
            Billing::markPaid($i3, 'cash');
            (new AdTrackingTask())->run();
            $this->assertSame([], self::adCalls(), $name);
            $this->assertSame(['skipped', 'skipped'], array_column(DB::all('SELECT status FROM ad_conversions WHERE ref = (SELECT number FROM invoices WHERE id = :id) ORDER BY channel', ['id' => $i3]), 'status'), $name);
        }

        // Not INR, or nothing to pay: nothing is sent.
        self::$calls = [];
        $i4 = Billing::createInvoice($h2, '2027-02-01', '2027-02-28', null, 1, 10.0);
        DB::query("UPDATE invoices SET currency = 'USD' WHERE id = :id", ['id' => $i4]);
        Billing::markPaid($i4, 'cash');
        $i5 = Billing::createInvoice($h2, '2027-03-01', '2027-03-31', null, 0, 99.0);
        Billing::markPaid($i5, 'cash');
        $this->assertSame([], self::adCalls());

        // Super Admin sees the list; never the secret.
        [, , $html] = (new AdminSession(self::$url, 'adroot'))->get('platform_ads.php');
        $this->assertStringContainsString($inv['number'], $html);
        $this->assertStringNotContainsString(self::META_TOKEN, $html);
        $this->assertStringNotContainsString(self::GA4_SECRET, $html);
    }

    /** Point 6 for AK Earn: by default no name / mobile / e-mail; partners are credited with the code saved at sign-up. */
    public function test6AkEarnWithoutPersonalData(): void
    {
        Settings::setPlatform('akearn_site_key', 'sk_ledtv01');
        Settings::setPlatform('akearn_site_secret', 'test-secret-1234567890');
        Settings::setPlatform('akearn_share_contact', '0');
        Settings::setPlatform('signup_mode', 'manual');
        Settings::flush();
        $this->assertFalse(AkEarn::shareContact());
        $tag = AkEarn::scriptTag();
        $this->assertStringContainsString('data-no-beacon="1"', $tag, 'ak-connect.js must not send typed mobile numbers');
        $this->assertStringContainsString('assets/js/ak-beacon.js', $tag, 'the page-view beacon still goes out');

        $_COOKIE = ['ak_ref' => 'akx7k2p', 'ak_vid' => str_repeat('ab', 16)];
        $r = Signup::register(['hotel_name' => 'Private Temple', 'city' => 'Dwarka', 'owner_name' => 'Ramesh Patel', 'mobile' => '+91 98250 12345',
            'email' => 'ramesh@private.test', 'tv_estimate' => 3, 'language' => 'gu', 'password' => 'TemplePass2026'], '10.1.0.9', 'test');
        $_COOKIE = [];
        $this->assertSame([], array_filter(self::$calls, static fn ($c) => ($c['json']['type'] ?? '') === 'lead'), 'no lead: AK Earn requires a mobile for it');
        Signup::approve((int) $r['id'], null);
        $hid = (int) DB::value('SELECT hotel_id FROM signups WHERE id = :id', ['id' => $r['id']]);
        $iid = Billing::createInvoice($hid, '2026-12-01', '2026-12-31', null, 2, 99.0);
        Billing::markPaid($iid, 'cash');
        $ev = array_values(array_filter(array_map(static fn ($c) => $c['json'], self::$calls), static fn ($j) => isset($j['event_id'])));
        $this->assertSame(['signup', 'order_created', 'payment_success'], array_column($ev, 'type'));
        $this->assertSame('signup-s' . $r['id'], $ev[0]['event_id']);
        foreach ($ev as $e) {
            $this->assertSame('AKX7K2P', $e['ref_code'], $e['type']);
            $this->assertArrayNotHasKey('customer_name', $e);
            $this->assertArrayNotHasKey('customer_mobile', $e);
            $this->assertArrayNotHasKey('email', $e['meta']);
        }
        foreach (self::$calls as $c) {
            self::assertNoPersonalData($c['raw'], 'Private Temple');
        }
        // The switch on the AK Earn page brings the old behaviour back.
        $root = new AdminSession(self::$url, 'adroot');
        $root->post('platform_akearn.php', ['op' => 'settings', 'ak_url' => '', 'ak_key' => 'sk_ledtv01', 'ak_secret' => '', 'ak_share' => '1']);
        Settings::flush();
        $this->assertTrue(AkEarn::shareContact());
        $root->post('platform_akearn.php', ['op' => 'settings', 'ak_url' => '', 'ak_key' => 'sk_ledtv01', 'ak_secret' => '']);
        Settings::flush();
        $this->assertFalse(AkEarn::shareContact());
    }
}
