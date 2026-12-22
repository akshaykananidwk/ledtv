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
        return array_values(array_filter(AkEarn::history(), static fn ($h) => str_starts_with($h['event_id'], 'app_download-')));
    }

    public function testTvAppDownloadIsReportedToAkEarn(): void
    {
        self::release();
        Settings::setPlatform('akearn_log', '[]');
        Settings::setPlatform('akearn_site_key', '');
        Settings::flush();
        // Not connected: download works, nothing is reported.
        [$s, $body] = self::get('app/', ['User-Agent: Mozilla/5.0 (Linux; Android 11)']);
        $this->assertSame(200, $s);
        $this->assertSame(str_repeat('APK', 2000), $body);
        $this->assertSame([], self::downloads());

        Settings::setPlatform('akearn_site_key', 'sk_test01');
        Settings::setPlatform('akearn_site_secret', 'secret-abcdefghijkl');
        Settings::flush();
        $vid = str_repeat('ab', 16);
        $cookie = ['Cookie: ak_ref=AKX7K2P; ak_vid=' . $vid, 'User-Agent: Mozilla/5.0 (Linux; Android 11)'];
        [$s, $body] = self::get('app/', $cookie);
        $this->assertSame(200, $s);
        $this->assertSame(str_repeat('APK', 2000), $body);
        $d = self::downloads();
        $this->assertCount(1, $d);
        $this->assertSame('visit', $d[0]['type']);
        $this->assertSame('AKX7K2P', $d[0]['ref']);
        $this->assertSame('processed', $d[0]['status']);
        $this->assertNull($d[0]['amount']);
        $this->assertStringEndsWith('-' . date('Ymd'), $d[0]['event_id']);

        // Same visitor again, a resumed part, a crawler and a HEAD request: no new event.
        self::get('app/', $cookie);
        self::get('app/', array_merge($cookie, ['Range: bytes=100-']));
        self::get('app/', ['User-Agent: Googlebot/2.1 (+http://www.google.com/bot.html)']);
        TestEnv::http('HEAD', self::$url . 'app/', null, ['User-Agent: Mozilla/5.0']);
        $this->assertCount(1, self::downloads());
        // Another visitor: one more (the event id differs).
        self::get('app/', ['Cookie: ak_vid=' . str_repeat('cd', 16), 'User-Agent: Mozilla/5.0 (Linux; Android 11)']);
        $d = self::downloads();
        $this->assertCount(2, $d);
        $this->assertNotSame($d[0]['event_id'], $d[1]['event_id']);
        $this->assertSame('', $d[0]['ref']);
    }
}
