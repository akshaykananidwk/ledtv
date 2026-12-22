<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 2.10.8 SEO and audience pages: /robots.txt (public pages allowed, panels / API / TV endpoints blocked,
 * sitemap named), /sitemap.xml (every public page in English, Gujarati and Hindi with hreflang links),
 * one landing page per audience (/for/{slug}: own title, description, h1, screenshot, canonical +
 * hreflang, translated, linked from the home page, unknown slug = 404) and the TV app download reported
 * to AK Earn (once per visitor per day, not for resumed parts or crawlers, never when not connected).
 */
final class AudiencePagesTest extends TestCase
{
    private static string $url;
    private static string $mockFile;
    private static array $files = [];

    public static function setUpBeforeClass(): void
    {
        TestEnv::resetDatabase();
        AppReleases::forget();
        Tenant::set(1);
        foreach (['DeviceHealthTask', 'AnalyticsTask'] as $t) {
            Settings::setPlatform('task_last_' . $t, (string) (time() + 86400));
        }
        Settings::setPlatform('signup_enabled', '1');
        Settings::setPlatform('demo_public_enabled', '0');
        Settings::flush();
        self::$mockFile = tempnam(sys_get_temp_dir(), 'akmock');
        file_put_contents(self::$mockFile, json_encode(['https://earn.akdwk.in/api/v1/events' => ['status' => 200,
            'body' => '{"status":"ok","results":[{"event_id":"x","status":"processed","error":null}]}']]));
        self::$url = TestEnv::startServer(HC_ROOT, __DIR__ . '/../../router.php', 2);
        TestEnv::writeConfig(HC_ROOT, self::$url, ['http_mock_file' => self::$mockFile]);
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$files as $f) {
            @unlink(HC_ROOT . '/storage/' . $f);
        }
        DB::query('DELETE FROM apk_releases');
        @unlink(self::$mockFile);
        Settings::setPlatform('akearn_site_key', '');
        Settings::setPlatform('akearn_site_secret', '');
        Settings::setPlatform('akearn_log', '[]');
        Settings::flush();
    }

    /** @return array{0:int,1:string,2:string} status, body, raw headers */
    private static function get(string $path, array $headers = [], ?string $jar = null): array
    {
        [$s, , $body, $head] = TestEnv::http('GET', self::$url . ltrim($path, '/'), null, $headers, $jar);
        return [$s, $body, $head];
    }

    public function testRobotsTxt(): void
    {
        [$s, $txt, $head] = self::get('robots.txt');
        $this->assertSame(200, $s);
        $this->assertMatchesRegularExpression('#content-type: text/plain#i', $head);
        $this->assertStringContainsString("User-agent: *\nAllow: /\n", $txt);
        foreach (['/admin/', '/api/', '/install/', '/player/', '/display/', '/g/', '/app/', '/advertise/', '/captcha.php'] as $p) {
            $this->assertStringContainsString("Disallow: $p\n", $txt);
        }
        // Public pages and their assets stay crawlable.
        foreach (['Disallow: /for', 'Disallow: /assets', 'Disallow: /signup', 'Disallow: /demo.php', "Disallow: /\n"] as $bad) {
            $this->assertStringNotContainsString($bad, $txt);
        }
        $this->assertStringContainsString('Sitemap: ' . self::$url . 'sitemap.xml', $txt);
    }

    public function testSitemapListsEveryPublicPageInEachLanguage(): void
    {
        foreach (['0' => false, '1' => true] as $demo => $hasDemo) {
            Settings::setPlatform('demo_public_enabled', $demo);
            Settings::flush();
            [$s, $xml, $head] = self::get('sitemap.xml');
            $this->assertSame(200, $s);
            $this->assertMatchesRegularExpression('#content-type: application/xml#i', $head);
            $doc = new DOMDocument();
            $this->assertTrue($doc->loadXML($xml), $xml);
            $x = new DOMXPath($doc);
            $x->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
            $x->registerNamespace('x', 'http://www.w3.org/1999/xhtml');
            $locs = array_map(static fn ($n) => $n->textContent, iterator_to_array($x->query('//s:url/s:loc')));
            $expected = [self::$url, self::$url . '?lang=gu', self::$url . '?lang=hi'];
            foreach (array_keys(Audiences::ALL) as $slug) {
                foreach (['', '?lang=gu', '?lang=hi'] as $q) {
                    $expected[] = self::$url . 'for/' . $slug . $q;
                }
            }
            if ($hasDemo) {
                array_push($expected, self::$url . 'demo.php', self::$url . 'demo.php?lang=gu', self::$url . 'demo.php?lang=hi');
            }
            $this->assertSame($expected, $locs);
            // Every entry links all three languages + x-default, and each link is itself listed.
            foreach ($x->query('//s:url') as $u) {
                $alts = [];
                foreach ($x->query('x:link[@rel="alternate"]', $u) as $l) {
                    $alts[$l->getAttribute('hreflang')] = $l->getAttribute('href');
                }
                $this->assertSame(['en', 'gu', 'hi', 'x-default'], array_keys($alts));
                $this->assertContains($x->query('s:loc', $u)->item(0)->textContent, $alts);
                foreach ($alts as $href) {
                    $this->assertContains($href, $locs);
                }
            }
            // No private page sneaks in.
            $this->assertDoesNotMatchRegularExpression('#/(admin|api|app|g|player|advertise)/|signup\.php#', implode("\n", $locs));
        }
        Settings::setPlatform('demo_public_enabled', '0');
        Settings::flush();
    }

    public function testEveryAudiencePageInEveryLanguage(): void
    {
        $titles = [];
        foreach (Audiences::ALL as $slug => $a) {
            $this->assertFileExists(HC_ROOT . '/assets/landing/for/' . $a['shot'][0]);
            [$w, $h] = getimagesize(HC_ROOT . '/assets/landing/for/' . $a['shot'][0]);
            $this->assertSame([$a['shot'][1], $a['shot'][2]], [$w, $h], $slug);
            foreach (['en', 'gu', 'hi'] as $lang) {
                [$s, $html, $head] = self::get('for/' . $slug . ($lang === 'en' ? '' : '?lang=' . $lang));
                $this->assertSame(200, $s, "$slug $lang");
                $this->assertFalse(TestEnv::hasPhpError($html), $html);
                $this->assertStringContainsString('<html lang="' . $lang . '"', $html);
                $this->assertSame(1, preg_match('#<title>([^<]+)</title>#', $html, $t));
                $this->assertSame(1, substr_count($html, '<h1'));
                $this->assertMatchesRegularExpression('#<meta name="description" content="[^"]{60,}">#u', $html);
                $canonical = self::$url . 'for/' . $slug . ($lang === 'en' ? '' : '?lang=' . $lang);
                $this->assertStringContainsString('<link rel="canonical" href="' . $canonical . '">', $html);
                $this->assertStringContainsString('hreflang="gu" href="' . self::$url . 'for/' . $slug . '?lang=gu"', $html);
                $this->assertStringContainsString('hreflang="hi" href="' . self::$url . 'for/' . $slug . '?lang=hi"', $html);
                $this->assertStringContainsString('hreflang="x-default" href="' . self::$url . 'for/' . $slug . '"', $html);
                $this->assertStringContainsString('assets/landing/for/' . $a['shot'][0], $html);
                $this->assertStringContainsString('<meta property="og:image" content="' . self::$url . 'assets/landing/for/' . $a['shot'][0] . '">', $html);
                $this->assertStringContainsString('signup.php', $html);
                $this->assertMatchesRegularExpression("#content-security-policy: default-src 'self'#i", $head);
                $this->assertStringNotContainsString('<script>', $html); // CSP: no inline script without nonce
                // JSON-LD parses and holds the FAQ.
                $this->assertSame(1, preg_match('#<script type="application/ld\+json"[^>]*>(.+?)</script>#s', $html, $m));
                $ld = json_decode($m[1], true);
                $this->assertIsArray($ld);
                $this->assertSame(['WebPage', 'BreadcrumbList', 'FAQPage'], array_column($ld['@graph'], '@type'));
                $titles[] = html_entity_decode($t[1]);
                if ($lang !== 'en') {
                    I18n::setLang($lang);
                    $this->assertNotSame($a['h1'], __($a['h1']), "$slug $lang h1 not translated");
                    $this->assertStringContainsString(e(__($a['lead'])), $html);
                    I18n::setLang('en');
                } else {
                    $this->assertStringContainsString(e($a['h1']), $html);
                }
            }
        }
        $this->assertCount(15, array_unique($titles), 'each page and language has its own title');
        // Also reachable without the rewrite.
        [$s, $html] = self::get('for.php?a=schools');
        $this->assertSame(200, $s);
        $this->assertStringContainsString('<link rel="canonical" href="' . self::$url . 'for/schools">', $html);
    }

    public function testUnknownAudienceIs404(): void
    {
        foreach (['for/nope', 'for.php?a=../index', 'for.php'] as $p) {
            [$s, $html] = self::get($p);
            $this->assertSame(404, $s, $p);
            $this->assertFalse(TestEnv::hasPhpError($html), $html);
            $this->assertStringContainsString('noindex', $html);
            $this->assertStringContainsString('for/temples', $html);
        }
    }

    public function testHomePageLinksToTheAudiencePages(): void
    {
        Cache::clear('landing');
        foreach (['en' => '', 'gu' => '?lang=gu'] as $q) {
            [, $html] = self::get($q);
            foreach (array_keys(Audiences::ALL) as $slug) {
                $this->assertStringContainsString('href="' . self::$url . 'for/' . $slug . $q . '"', $html);
            }
        }
    }

    private static function release(): void
    {
        $rel = 'apk/test-aud-' . bin2hex(random_bytes(3)) . '.apk';
        @mkdir(HC_ROOT . '/storage/apk', 0775, true);
        $body = str_repeat('APK', 2000);
        file_put_contents(HC_ROOT . '/storage/' . $rel, $body);
        self::$files[] = $rel;
        DB::insert('apk_releases', ['hotel_id' => null, 'version_name' => '2.6.6', 'version_code' => 266, 'file_path' => $rel,
            'file_size' => strlen($body), 'sha256' => hash('sha256', $body), 'notes' => '', 'is_required' => 0, 'rollout' => 'all', 'created_at' => now()]);
    }

    private static function downloads(): array
    {
        usleep(300000); // the event is sent after the APK (shutdown function)
        Settings::flush();
        return array_values(array_filter(AkEarn::history(), static fn ($h) => $h['type'] === 'visit' || str_starts_with($h['event_id'], 'app_download-')));
    }

    /**
     * 2.10.9: the TV app download is NOT sent to AK Earn any more (a "visit" counts as a partner visit and lowers the
     * conversion rate). The APK is still served; GA4 / Meta measure the click in the browser after consent.
     */
    public function testTvAppDownloadIsNotSentToAkEarn(): void
    {
        self::release();
        Settings::setPlatform('akearn_log', '[]');
        Settings::setPlatform('akearn_site_key', 'sk_test01');
        Settings::setPlatform('akearn_site_secret', 'secret-abcdefghijkl');
        Settings::flush();
        $cookie = ['Cookie: ak_ref=AKX7K2P; ak_vid=' . str_repeat('ab', 16), 'User-Agent: Mozilla/5.0 (Linux; Android 11)'];
        [$s, $body] = self::get('app/', $cookie);
        $this->assertSame(200, $s);
        $this->assertSame(str_repeat('APK', 2000), $body);
        self::get('app/', ['User-Agent: Mozilla/5.0 (Linux; Android 11)']);
        $this->assertSame([], self::downloads());
        $this->assertFalse(method_exists('AkEarn', 'appDownload'));
        Settings::setPlatform('akearn_site_key', '');
        Settings::setPlatform('akearn_site_secret', '');
        Settings::flush();
    }

    /** 2.10.9 each screenshot carries a visible "Sample screen" label in the page language. */
    public function testScreenshotsAreLabelledAsSample(): void
    {
        foreach (['en' => 'Sample screen', 'gu' => 'નમૂનાની સ્ક્રીન', 'hi' => 'नमूना स्क्रीन'] as $lang => $label) {
            foreach (array_keys(Audiences::ALL) as $slug) {
                [$s, $html] = self::get('for/' . $slug . ($lang !== 'en' ? '?lang=' . $lang : ''));
                $this->assertSame(200, $s);
                $this->assertMatchesRegularExpression('#<figure class="aud-shot[^"]*">\s*<span class="aud-sample">' . preg_quote($label, '#') . '</span>\s*<div class="aud-frame"><img #u', $html, "$slug $lang");
            }
        }
    }

    /**
     * 2.10.10 WhatsApp button on the home page, the /for/ pages and the sign-up form, in 3 languages, to the support
     * number saved in admin (also without "+"), with a ready message naming the page. Inline, never floating.
     */
    public function testWhatsAppButtonWithPageMessage(): void
    {
        $this->assertSame('917016034943', Landing::whatsappNumber('917016034943'));
        $this->assertSame('917016034943', Landing::whatsappNumber('+91 70160 34943'));
        $this->assertSame('917016034943', Landing::whatsappNumber('70160 34943'));
        $this->assertSame('917016034943', Landing::whatsappNumber('070160 34943'));
        $this->assertSame('14155550123', Landing::whatsappNumber('+1 415 555 0123'));
        $this->assertNull(Landing::whatsappNumber('0288 2234567'), 'landline');
        $this->assertNull(Landing::whatsappNumber(''));

        $prev = (string) Settings::platform('platform_support_phone', '');
        Settings::setPlatform('signup_enabled', '1');
        Settings::setPlatform('platform_support_phone', '917016034943'); // as saved on the live site
        Settings::flush();
        Cache::clear();
        $pages = [
            '' => ['en' => 'Home', 'gu' => 'હોમ', 'hi' => 'होम'],
            'for/temples' => ['en' => 'Temples & religious places', 'gu' => __('Temples & religious places'), 'hi' => null],
            'signup.php' => ['en' => 'Free trial sign-up', 'gu' => 'ફ્રી ટ્રાયલ રજીસ્ટ્રેશન', 'hi' => 'फ़्री ट्रायल रजिस्ट्रेशन'],
        ];
        $hello = ['en' => 'Hello! I came from the', 'gu' => 'નમસ્તે! હું તમારી વેબસાઇટના', 'hi' => 'नमस्ते! मैं आपकी वेबसाइट के'];
        $label = ['en' => 'Chat on WhatsApp', 'gu' => 'WhatsApp પર વાત કરો', 'hi' => 'WhatsApp पर बात करें'];
        foreach ($pages as $path => $names) {
            foreach (['en', 'gu', 'hi'] as $lang) {
                $url = $path . ($lang !== 'en' ? '?lang=' . $lang : '');
                [$st, $html] = self::get($url);
                $this->assertSame(200, $st, $url);
                $this->assertSame(1, preg_match_all('#<a class="btn btn-(wa btn-lg|success)" id="(waHero|waSignup)" href="https://wa\.me/917016034943\?text=([^"]+)" target="_blank" rel="noopener"><i class="bi bi-whatsapp" aria-hidden="true"></i> ([^<]+)</a>#u', $html, $m), $url);
                $text = rawurldecode(html_entity_decode($m[3][0]));
                $this->assertStringStartsWith($hello[$lang], $text, $url);
                if ($names[$lang] !== null) {
                    $this->assertStringContainsString('"' . ($lang === 'gu' && $path === 'for/temples' ? 'મંદિર અને ધાર્મિક સ્થળો' : $names[$lang]) . '"', $text, $url);
                }
                $this->assertStringContainsString(self::$url . $path, $text, 'the page URL is in the message');
                $this->assertSame($label[$lang], trim($m[4][0]), $url);
                $this->assertStringNotContainsString('wa-float', $html, 'no floating button');
            }
        }
        $css = (string) file_get_contents(HC_ROOT . '/assets/landing/landing.css');
        $this->assertStringNotContainsString('fixed', substr($css, (int) strpos($css, '2.10.10 WhatsApp button')), 'inline, never fixed over other content');
        // Home and /for/ pages also have it in the closing call to action.
        $this->assertStringContainsString('id="waFinal"', self::get('')[1]);
        $this->assertStringContainsString('id="waFinal"', self::get('for/clinics')[1]);
        // On the sign-up form it comes after the "Start free trial" button, outside the form.
        $html = self::get('signup.php')[1];
        $this->assertGreaterThan(strpos($html, '</form>'), strpos($html, 'id="waSignup"'));

        // No usable number: no button.
        Settings::setPlatform('platform_support_phone', '0288 2234567');
        Settings::flush();
        Cache::clear();
        foreach (array_keys($pages) as $path) {
            $this->assertStringNotContainsString('wa.me', self::get($path)[1], $path);
        }
        Settings::setPlatform('platform_support_phone', $prev);
        Settings::flush();
        Cache::clear();
    }
}
