<?php
declare(strict_types=1);

/**
 * 2.10.9 Ad tracking: Google Analytics 4, Meta Pixel and Google Ads (docs/modules/ad_tracking.md).
 *
 * Everything is off while its admin field is empty (Super Admin → Ad tracking). AK Earn (core/AkEarn.php) is
 * separate and keeps working as before.
 *
 * Browser (public pages only: home, audience pages, sign-up, demo): the Google / Meta scripts are loaded by
 * assets/js/ads.js ONLY after the visitor accepts cookies in the banner. Events:
 *   sign_up          sign-up form accepted (queued in the session, sent on the next page)   GA4 sign_up · Meta CompleteRegistration · Google Ads conversion (ID + label)
 *   tv_app_download  click on a link to /app                                                 GA4 tv_app_download · Meta TvAppDownload (custom)
 *   whatsapp_click   click on a wa.me / api.whatsapp.com link                                GA4 whatsapp_click · Meta Contact
 *   call_click       click on a tel: link                                                    GA4 call_click · Meta Contact
 *
 * Server (there is no online payment): when the Super Admin marks an invoice paid, a "purchase" with the invoice
 * amount before GST in INR goes to GA4 (Measurement Protocol: Measurement ID + API secret) and, when a Conversions API token
 * is saved, to Meta. One row per invoice number and platform in ad_conversions = sent at most once, also when the
 * invoice is marked unpaid and paid again. Failed sends are retried by AdTrackingTask.
 *
 * Never sent: names, phone numbers, e-mail addresses, guest data, the hotel's name. Only pseudonymous ids
 * (GA client id, Meta _fbp / _fbc, a hash of the customer number). The purchase is sent only for customers who
 * accepted cookies at sign-up; for the others nothing is sent.
 *
 * Where a visitor came from (utm_source, utm_medium, utm_campaign, gclid, fbclid) is kept in a first-party
 * cookie (hc_src, last click wins, 90 days), saved on the sign-up, copied to the customer and to each invoice.
 */
final class AdTracking
{
    public const CONSENT_COOKIE = 'hc_consent';
    public const SOURCE_COOKIE = 'hc_src';
    public const SOURCE_KEYS = ['utm_source' => 100, 'utm_medium' => 100, 'utm_campaign' => 150, 'gclid' => 255, 'fbclid' => 255];
    private const SESSION_KEY = 'hc_ads_queue';
    private const MAX_ATTEMPTS = 6;
    public const GA4_URL = 'https://www.google-analytics.com/mp/collect';
    public const META_URL = 'https://graph.facebook.com';

    // ---- settings ---------------------------------------------------------------------------------------------

    public static function config(): array
    {
        $g = static fn (string $k): string => trim((string) Settings::platform($k, ''));
        return [
            'ga4_id' => $g('ads_ga4_id'), 'ga4_secret' => $g('ads_ga4_secret'),
            'meta_pixel' => $g('ads_meta_pixel'), 'meta_token' => $g('ads_meta_token'),
            'gads_id' => $g('ads_gads_id'), 'gads_label' => $g('ads_gads_label'),
        ];
    }

    public static function ga4(): bool
    {
        return self::config()['ga4_id'] !== '';
    }

    public static function meta(): bool
    {
        return self::config()['meta_pixel'] !== '';
    }

    /** Google Ads needs both the conversion ID and the label. */
    public static function gads(): bool
    {
        $c = self::config();
        return $c['gads_id'] !== '' && $c['gads_label'] !== '';
    }

    public static function browserEnabled(): bool
    {
        try {
            return self::ga4() || self::meta() || self::gads();
        } catch (Throwable) {
            return false;
        }
    }

    /** Platforms that receive the plan payment from the server. */
    public static function serverChannels(): array
    {
        $c = self::config();
        $out = [];
        if ($c['ga4_id'] !== '' && $c['ga4_secret'] !== '') {
            $out[] = 'ga4';
        }
        if ($c['meta_pixel'] !== '' && $c['meta_token'] !== '') {
            $out[] = 'meta';
        }
        return $out;
    }

    /**
     * Save the Super Admin form. Empty secret field = keep the saved one; clear_* = remove it.
     * @return string[] errors
     */
    public static function saveConfig(array $in): array
    {
        $v = static fn (string $k): string => trim((string) ($in[$k] ?? ''));
        $ga4 = strtoupper($v('ga4_id'));
        $pixel = $v('meta_pixel');
        $gads = strtoupper($v('gads_id'));
        $label = $v('gads_label');
        $e = [];
        if ($ga4 !== '' && !preg_match('/^G-[A-Z0-9]{4,20}$/', $ga4)) {
            $e[] = __('The GA4 Measurement ID looks like G-XXXXXXXXXX.');
        }
        if ($pixel !== '' && !preg_match('/^\d{6,20}$/', $pixel)) {
            $e[] = __('The Meta Pixel ID is a number (6–20 digits).');
        }
        if ($gads !== '' && !preg_match('/^AW-\d{6,15}$/', $gads)) {
            $e[] = __('The Google Ads ID looks like AW-123456789.');
        }
        if ($label !== '' && !preg_match('/^[A-Za-z0-9_-]{4,64}$/', $label)) {
            $e[] = __('The Google Ads conversion label has invalid characters.');
        }
        if (($gads === '') !== ($label === '')) {
            $e[] = __('Google Ads needs both the ID and the conversion label.');
        }
        foreach (['ga4_secret' => __('GA4 API secret'), 'meta_token' => __('Meta Conversions API token')] as $k => $name) {
            $s = $v($k);
            if ($s !== '' && (strlen($s) < 8 || strlen($s) > 400 || preg_match('/\s/', $s))) {
                $e[] = __(':name: 8–400 characters without spaces.', ['name' => $name]);
            }
        }
        if ($e) {
            return $e;
        }
        Settings::setPlatform('ads_ga4_id', $ga4);
        Settings::setPlatform('ads_meta_pixel', $pixel);
        Settings::setPlatform('ads_gads_id', $gads);
        Settings::setPlatform('ads_gads_label', $label);
        foreach (['ga4_secret' => 'ads_ga4_secret', 'meta_token' => 'ads_meta_token'] as $k => $key) {
            if ($v($k) !== '') {
                Settings::setPlatform($key, $v($k));
            } elseif (!empty($in['clear_' . $k])) {
                Settings::setPlatform($key, '');
            }
        }
        if ($ga4 === '') {
            Settings::setPlatform('ads_ga4_secret', '');
        }
        if ($pixel === '') {
            Settings::setPlatform('ads_meta_token', '');
        }
        Settings::flush();
        ActivityLog::add('platform_ads_settings', 'settings', null, 'Ad tracking settings saved', null);
        return [];
    }

    // ---- consent + where the visitor came from ----------------------------------------------------------------

    /** 'all' (accepted), 'necessary' (declined) or '' (not asked yet). */
    public static function consent(): string
    {
        $c = $_COOKIE[self::CONSENT_COOKIE] ?? '';
        return in_array($c, ['all', 'necessary'], true) ? $c : '';
    }

    private static function cookiePath(): string
    {
        return parse_url(base_url(), PHP_URL_PATH) ?: '/';
    }

    private static function clean(string $key, mixed $raw): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $s = trim((string) preg_replace('/[\x00-\x1F\x7F<>"\'`\\\\]+/u', '', $raw));
        if (in_array($key, ['gclid', 'fbclid'], true)) {
            $s = (string) preg_replace('/[^A-Za-z0-9_.\-]/', '', $s);
        }
        return mb_substr($s, 0, self::SOURCE_KEYS[$key] ?? 100);
    }

    /** utm_* / gclid / fbclid of the current URL (all five, '' when missing) or null when none is set. */
    public static function fromQuery(array $get): ?array
    {
        $out = [];
        foreach (self::SOURCE_KEYS as $k => $_) {
            $out[$k] = self::clean($k, $get[$k] ?? '');
        }
        return array_filter($out, static fn ($x) => $x !== '') ? $out : null;
    }

    /**
     * Call at the top of public pages, before any output: a URL with utm_* / gclid / fbclid replaces the saved source
     * (last click wins). First-party cookie, no personal data. Returns the current source or null.
     */
    public static function capture(): ?array
    {
        try {
            $q = self::fromQuery($_GET);
            if ($q !== null) {
                $q['t'] = time();
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    setcookie(self::SOURCE_COOKIE, (string) json_encode($q), [
                        'expires' => time() + 90 * 86400, 'path' => self::cookiePath(),
                        'secure' => is_https(), 'httponly' => true, 'samesite' => 'Lax',
                    ]);
                }
                $_COOKIE[self::SOURCE_COOKIE] = (string) json_encode($q);
                return $q;
            }
            return self::source();
        } catch (Throwable) {
            return null;
        }
    }

    /** Saved source of this visitor (current URL first, then the hc_src cookie) or null. */
    public static function source(): ?array
    {
        $q = self::fromQuery($_GET);
        if ($q !== null) {
            return $q + ['t' => time()];
        }
        $c = json_decode((string) ($_COOKIE[self::SOURCE_COOKIE] ?? ''), true);
        if (!is_array($c)) {
            return null;
        }
        $out = self::fromQuery($c);
        return $out === null ? null : $out + ['t' => max(0, (int) ($c['t'] ?? 0))];
    }

    /**
     * Pseudonymous browser ids for the server-side purchase (GA client id from _ga, Meta _fbp / _fbc), only when the
     * visitor accepted cookies. Always records the consent answer.
     */
    public static function clientIds(?array $src = null): array
    {
        $out = ['consent' => self::consent() === 'all' ? 1 : 0];
        if (!$out['consent']) {
            return $out;
        }
        if (preg_match('/^GA\d\.\d+\.(\d+\.\d+)$/', (string) ($_COOKIE['_ga'] ?? ''), $m)) {
            $out['ga_cid'] = $m[1];
        }
        if (preg_match('/^fb\.\d\.\d+\.\d+$/', (string) ($_COOKIE['_fbp'] ?? ''))) {
            $out['fbp'] = (string) $_COOKIE['_fbp'];
        }
        $fbc = (string) ($_COOKIE['_fbc'] ?? '');
        if (preg_match('/^fb\.\d\.\d+\.[A-Za-z0-9_.\-]{8,255}$/', $fbc)) {
            $out['fbc'] = $fbc;
        } elseif (($src['fbclid'] ?? '') !== '') {
            $out['fbc'] = 'fb.1.' . (max(1, (int) ($src['t'] ?? time())) * 1000) . '.' . $src['fbclid'];
        }
        return $out;
    }

    /** Migration 040 applied? (Sign-ups must keep working during an update, before the migration has run.) */
    public static function schemaReady(): bool
    {
        static $ok = null;
        try {
            return $ok ??= Migrator::hasColumn(DB::pdo(), 'signups', 'ad_client') && Migrator::hasColumn(DB::pdo(), 'invoices', 'gclid');
        } catch (Throwable) {
            return false;
        }
    }

    /** Columns for a new sign-up row ([] before migration 040). */
    public static function signupColumns(): array
    {
        try {
            if (!self::schemaReady()) {
                return [];
            }
            $src = self::source() ?? [];
            $cols = [];
            foreach (self::SOURCE_KEYS as $k => $_) {
                $cols[$k] = ($src[$k] ?? '') !== '' ? $src[$k] : null;
            }
            $cols['ad_client'] = json_encode(self::clientIds($src));
            return $cols;
        } catch (Throwable $e) {
            Logger::error('AdTracking signupColumns: ' . $e->getMessage());
            return [];
        }
    }

    /** The five source columns of a row (null for empty). */
    public static function sourceOf(array $row): array
    {
        $out = [];
        foreach (self::SOURCE_KEYS as $k => $_) {
            $out[$k] = isset($row[$k]) && $row[$k] !== '' ? (string) $row[$k] : null;
        }
        return $out;
    }

    /** Admin: table rows (<tr>) with the saved source of a sign-up / customer / invoice; '' when there is none. */
    public static function sourceRows(array $row, string $thClass = 'ps-3 text-muted fw-normal'): string
    {
        $out = '';
        foreach (self::sourceOf($row) as $k => $v) {
            if ($v !== null) {
                $out .= '<tr><th class="' . e($thClass) . '">' . e($k) . '</th><td class="mono small text-break">' . e($v) . '</td></tr>';
            }
        }
        return $out;
    }

    /** Admin: one short line "google / cpc / diwali · gclid · fbclid" ('' when none). */
    public static function sourceLine(array $row): string
    {
        $s = self::sourceOf($row);
        $parts = array_values(array_filter([$s['utm_source'], $s['utm_medium'], $s['utm_campaign']], static fn ($x) => $x !== null));
        $line = implode(' / ', $parts);
        foreach (['gclid', 'fbclid'] as $k) {
            if ($s[$k] !== null) {
                $line .= ($line !== '' ? ' · ' : '') . $k;
            }
        }
        return $line;
    }

    public static function hasSource(array $row): bool
    {
        return (bool) array_filter(self::sourceOf($row));
    }

    // ---- browser tags -----------------------------------------------------------------------------------------

    /** Remember a browser event for the next page that prints the tags (e.g. after the sign-up redirect). */
    public static function queue(string $event, array $params = []): void
    {
        try {
            if (!self::browserEnabled() || session_status() !== PHP_SESSION_ACTIVE) {
                return;
            }
            $q = is_array($_SESSION[self::SESSION_KEY] ?? null) ? $_SESSION[self::SESSION_KEY] : [];
            $q[] = ['e' => $event, 'p' => $params];
            $_SESSION[self::SESSION_KEY] = array_slice($q, -5);
        } catch (Throwable) {
        }
    }

    public static function hasQueued(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION[self::SESSION_KEY]) && self::browserEnabled();
    }

    /** Take the queued events (once). */
    public static function takeQueued(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !is_array($_SESSION[self::SESSION_KEY] ?? null)) {
            return [];
        }
        $q = $_SESSION[self::SESSION_KEY];
        unset($_SESSION[self::SESSION_KEY]);
        return $q;
    }

    /** CSP sources for pages with a strict policy: [script-src, connect-src, frame-src] additions ('' when off). */
    public static function csp(): array
    {
        if (!self::browserEnabled()) {
            return ['', '', ''];
        }
        return [
            ' https://www.googletagmanager.com https://connect.facebook.net https://www.googleadservices.com https://googleads.g.doubleclick.net',
            ' https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com https://*.g.doubleclick.net https://www.google.com https://www.googleadservices.com https://www.facebook.com https://connect.facebook.net',
            ' https://td.doubleclick.net https://www.googletagmanager.com',
        ];
    }

    /**
     * Banner + loader for public pages (before </body>). '' when no ad platform is set. The Google / Meta scripts
     * are loaded by ads.js only after "Accept".
     */
    public static function tags(): string
    {
        try {
            if (!self::browserEnabled()) {
                return '';
            }
            $c = self::config();
            $cfg = [
                'ga4' => $c['ga4_id'] ?: null,
                'meta' => $c['meta_pixel'] ?: null,
                'gads' => self::gads() ? $c['gads_id'] : null,
                'gadsLabel' => self::gads() ? $c['gads_label'] : null,
                'consent' => self::consent(),
                'cookie' => self::CONSENT_COOKIE, 'path' => self::cookiePath(), 'secure' => is_https(),
                'events' => self::takeQueued(),
                'text' => [
                    'msg' => __('We use necessary cookies for log in and security. With your permission we also use Google and Meta cookies to measure our ads.'),
                    'accept' => __('Accept all'), 'reject' => __('Only necessary'), 'label' => __('Cookie consent'),
                ],
            ];
            $json = (string) json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
            return '<link rel="stylesheet" href="' . e(asset('css/ads.css')) . '">'
                . '<script type="application/json" id="hc-ads-cfg">' . $json . '</script>'
                . '<script src="' . e(asset('js/ads.js')) . '" defer></script>';
        } catch (Throwable $e) {
            Logger::error('AdTracking tags: ' . $e->getMessage());
            return '';
        }
    }

    /** Small "cookie settings" link for page footers ('' when off). */
    public static function settingsLink(): string
    {
        return self::browserEnabled() ? '<a href="#" data-hc-consent-open>' . e(__('Cookie settings')) . '</a>' : '';
    }

    // ---- server-side plan payment -----------------------------------------------------------------------------

    /** Invoice marked paid: send a purchase to each server platform, once per invoice number. Never throws. */
    public static function invoicePaid(int $invoiceId): void
    {
        try {
            $channels = self::serverChannels();
            if (!$channels) {
                return;
            }
            $inv = DB::one('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]);
            if (!$inv || $inv['status'] !== 'paid' || (float) $inv['amount'] <= 0 || strtoupper((string) $inv['currency']) !== 'INR') {
                return;
            }
            foreach ($channels as $ch) {
                DB::query(
                    'INSERT IGNORE INTO ad_conversions (event, ref, channel, hotel_id, value, currency, status, created_at)
                     VALUES (\'purchase\', :r, :c, :h, :v, \'INR\', \'pending\', :n)',
                    ['r' => (string) $inv['number'], 'c' => $ch, 'h' => $inv['hotel_id'] ?: null, 'v' => round((float) $inv['amount'], 2), 'n' => now()]
                );
                $row = DB::one("SELECT * FROM ad_conversions WHERE event = 'purchase' AND ref = :r AND channel = :c", ['r' => (string) $inv['number'], 'c' => $ch]);
                if ($row && in_array($row['status'], ['pending', 'failed'], true)) {
                    self::deliver($row, $inv);
                }
            }
        } catch (Throwable $e) {
            Logger::error('AdTracking invoicePaid: ' . $e->getMessage());
        }
    }

    /** Retry pending / failed purchases (AdTrackingTask). Returns the number sent. */
    public static function retry(int $max = 50): int
    {
        $sent = 0;
        try {
            if (!self::serverChannels()) {
                return 0;
            }
            $rows = DB::all("SELECT * FROM ad_conversions WHERE status IN ('pending', 'failed') AND attempts < :a ORDER BY id LIMIT " . max(1, $max), ['a' => self::MAX_ATTEMPTS]);
            foreach ($rows as $row) {
                $inv = DB::one('SELECT * FROM invoices WHERE number = :n', ['n' => $row['ref']]);
                if ($inv && $inv['status'] === 'paid' && self::deliver($row, $inv)) {
                    $sent++;
                }
            }
        } catch (Throwable $e) {
            Logger::error('AdTracking retry: ' . $e->getMessage());
        }
        return $sent;
    }

    /** Send one ad_conversions row; updates its status. */
    private static function deliver(array $row, array $inv): bool
    {
        if (!in_array($row['channel'], self::serverChannels(), true)) {
            return false;
        }
        $payload = self::purchasePayload((string) $row['channel'], $inv);
        if ($payload === null) {
            DB::update('ad_conversions', ['status' => 'skipped', 'last_error' => 'customer did not accept cookies: not sent'], 'id = :id', ['id' => $row['id']]);
            return false;
        }
        [$url, $body] = $payload;
        $r = Http::request('POST', $url, ['Content-Type: application/json'], (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 8, null, false);
        $ok = $r['status'] >= 200 && $r['status'] < 300;
        $err = '';
        if (!$ok) {
            $j = json_decode((string) $r['body'], true);
            $err = (string) ($j['error']['message'] ?? $r['error'] ?? ('HTTP ' . $r['status']));
            // Never store a token that an error message might repeat.
            $err = str_replace(array_filter([self::config()['meta_token'], self::config()['ga4_secret']]), '***', $err);
        }
        DB::update('ad_conversions', [
            'status' => $ok ? 'sent' : 'failed',
            'attempts' => (int) $row['attempts'] + 1,
            'last_error' => $ok ? null : mb_substr($err !== '' ? $err : 'HTTP ' . $r['status'], 0, 255),
            'sent_at' => $ok ? now() : null,
        ], 'id = :id', ['id' => $row['id']]);
        return $ok;
    }

    /** Pseudonymous customer key: never the customer number itself. */
    private static function customerKey(int $hotelId): string
    {
        return hash('sha256', 'hc-customer|' . $hotelId . '|' . (string) Config::get('app_key', base_url()));
    }

    /**
     * [url, body] of a purchase for one platform, or null when it cannot be sent without personal data.
     * Body = only invoice number, amounts, plan and pseudonymous ids.
     */
    public static function purchasePayload(string $channel, array $inv): ?array
    {
        $c = self::config();
        $hid = (int) ($inv['hotel_id'] ?? 0);
        $client = $hid ? json_decode((string) DB::value('SELECT ad_client FROM hotels WHERE id = :id', ['id' => $hid]), true) : null;
        $client = is_array($client) ? $client : [];
        // 2.10.9: only for customers who accepted cookies at sign-up; otherwise nothing is sent (row = skipped).
        if (empty($client['consent'])) {
            return null;
        }
        // Value before GST (invoice amount without tax), like the other akdwk.in sites.
        $value = round((float) $inv['amount'], 2);
        $paidAt = (int) strtotime((string) ($inv['paid_at'] ?? 'now')) ?: time();
        $planCode = AkEarn::planCode(($pid = DB::value('SELECT id FROM plans WHERE name = :n', ['n' => (string) $inv['plan_name']])) ? (int) $pid : null) ?? 'service';
        if ($channel === 'ga4') {
            $cid = ($client['ga_cid'] ?? '') !== '' ? (string) $client['ga_cid']
                : 'hc.' . hexdec(substr(self::customerKey($hid), 0, 12)); // accepted, but no GA cookie yet: a pseudonymous id per customer
            $body = [
                'client_id' => $cid,
                // GA4 only accepts timestamps up to 72 hours back.
                'timestamp_micros' => (string) (max($paidAt, time() - 71 * 3600) * 1000000),
                'events' => [[
                    'name' => 'purchase',
                    'params' => [
                        'transaction_id' => (string) $inv['number'],
                        'value' => $value,
                        'currency' => 'INR',
                        'items' => [[
                            'item_id' => $planCode, 'item_name' => (string) ($inv['plan_name'] ?: 'TV management service'),
                            'price' => round((float) $inv['unit_price'], 2), 'quantity' => max(1, (int) $inv['tv_count']),
                        ]],
                        'engagement_time_msec' => 1,
                    ],
                ]],
            ];
            return [self::GA4_URL . '?measurement_id=' . rawurlencode($c['ga4_id']) . '&api_secret=' . rawurlencode($c['ga4_secret']), $body];
        }
        if ($channel === 'meta') {
            $user = ['external_id' => [self::customerKey($hid)]];
            foreach (['fbp', 'fbc'] as $k) {
                if (($client[$k] ?? '') !== '') {
                    $user[$k] = (string) $client[$k];
                }
            }
            $body = ['data' => [[
                'event_name' => 'Purchase',
                'event_time' => max($paidAt, time() - 6 * 86400), // Meta accepts events up to 7 days back
                'event_id' => 'purchase-' . $inv['number'],
                'action_source' => 'system_generated',
                'user_data' => $user,
                'custom_data' => [
                    'value' => $value, 'currency' => 'INR', 'order_id' => (string) $inv['number'],
                    'content_ids' => [$planCode], 'content_type' => 'product', 'num_items' => max(1, (int) $inv['tv_count']),
                ],
            ]]];
            return [self::META_URL . '/' . rawurlencode($c['meta_pixel']) . '/events?access_token=' . rawurlencode($c['meta_token']), $body];
        }
        return null;
    }

    /** Last purchases sent from the server (admin page). */
    public static function recent(int $n = 20): array
    {
        try {
            return DB::all('SELECT event, ref, channel, value, currency, status, attempts, last_error, created_at, sent_at FROM ad_conversions ORDER BY id DESC LIMIT ' . max(1, $n));
        } catch (Throwable) {
            return [];
        }
    }
}
