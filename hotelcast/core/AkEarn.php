<?php
declare(strict_types=1);

/**
 * 2.10.5 AK Earn partner / commission connector (https://earn.akdwk.in, docs/modules/ak_earn.md).
 *
 * Same protocol as the official AK Connect PHP SDK (ak-connect.php v1): signed JSON POSTs
 * (X-AK-Key, X-AK-Timestamp, X-AK-Nonce, X-AK-Signature = hex HMAC-SHA256(secret, ts \n nonce \n body)),
 * deterministic event ids (the master ignores duplicates), failed requests (network, 5xx, 429) queued and retried.
 * Differences from the SDK: the site key / secret are entered by the Super Admin (platform settings, the secret
 * is never printed back or logged), requests go through Http (mockable in tests), the retry queue is a platform
 * setting flushed by AkEarnTask, and every call is fail-safe: tracking never throws into a user flow.
 *
 * Events sent by this site:
 *  - lead          public sign-up form submitted (Signup::register) — carries the visitor's ak_ref / ak_vid
 *  - signup        customer account created (Signup::provision), with the ref captured at sign-up
 *  - order_created invoice created (Billing::createInvoice)
 *  - payment_success first paid invoice of a customer (Billing::markPaid) — creates commission on the master
 *  - renewal       later paid invoices of the same customer
 *  - cancel        unpaid invoice cancelled
 * 2.10.9: no name / mobile / e-mail unless the Super Admin switches on "share customer contact" (shareContact()).
 * Plans are synced as products (code plan-<id>, price per TV per month).
 */
final class AkEarn
{
    public const DEFAULT_URL = 'https://earn.akdwk.in';
    public const QUEUE_KEY = 'akearn_queue';
    public const LOG_KEY = 'akearn_log';
    private const QUEUE_MAX = 500;
    private const QUEUE_DAYS = 7;
    private static bool $flushed = false;
    /** Set while an invoice is still being completed (Signup::requestUpgrade sets the plan afterwards). */
    public static bool $holdInvoice = false;

    public static function config(): array
    {
        $url = rtrim(trim((string) Settings::platform('akearn_url', self::DEFAULT_URL)), '/');
        return [
            'url' => $url !== '' ? $url : self::DEFAULT_URL,
            'key' => trim((string) Settings::platform('akearn_site_key', '')),
            'secret' => trim((string) Settings::platform('akearn_site_secret', '')),
        ];
    }

    /**
     * 2.10.9: send the customer's name, mobile and e-mail to AK Earn? Off by default (no personal data in any event).
     * Off: no "lead" event (AK Earn requires a mobile for it), signup / invoice events carry only the partner code
     * and visitor id saved at sign-up, and the AK Earn browser script does not send typed mobile numbers.
     */
    public static function shareContact(): bool
    {
        return (string) Settings::platform('akearn_share_contact', '0') === '1';
    }

    public static function enabled(): bool
    {
        $c = self::config();
        return $c['key'] !== '' && $c['secret'] !== '';
    }

    /** Save the Super Admin form. Empty secret = keep the saved one. @return string[] errors */
    public static function saveConfig(array $in): array
    {
        $url = rtrim(trim((string) ($in['url'] ?? '')), '/');
        $key = trim((string) ($in['key'] ?? ''));
        $secret = trim((string) ($in['secret'] ?? ''));
        $e = [];
        if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($url), 'https://'))) {
            $e[] = __('The AK Earn URL must start with https://.');
        }
        if ($key !== '' && !preg_match('/^[A-Za-z0-9_-]{4,100}$/', $key)) {
            $e[] = __('The site key has invalid characters.');
        }
        if ($secret !== '' && (strlen($secret) < 8 || strlen($secret) > 200 || preg_match('/\s/', $secret))) {
            $e[] = __('The site secret must be 8–200 characters without spaces.');
        }
        if ($e) {
            return $e;
        }
        Settings::setPlatform('akearn_url', $url !== '' ? $url : self::DEFAULT_URL);
        Settings::setPlatform('akearn_site_key', $key);
        if (array_key_exists('share_contact', $in)) {
            Settings::setPlatform('akearn_share_contact', !empty($in['share_contact']) ? '1' : '0');
        }
        if ($secret !== '') {
            Settings::setPlatform('akearn_site_secret', $secret);
        }
        if ($key === '') {
            Settings::setPlatform('akearn_site_secret', ''); // disconnect
        }
        Settings::flush();
        ActivityLog::add('platform_akearn_settings', 'settings', null, 'AK Earn connector ' . ($key !== '' ? 'saved' : 'disconnected'), null);
        return [];
    }

    /** Browser script for public pages (site key only, no secret). '' when not connected. */
    public static function scriptTag(): string
    {
        try {
            if (!self::enabled()) {
                return '';
            }
            $c = self::config();
            if (self::shareContact()) {
                return '<script src="' . e($c['url'] . '/connector/ak-connect.js') . '" data-site-key="' . e($c['key']) . '" defer></script>';
            }
            // 2.10.9 no personal data: data-no-beacon stops ak-connect.js from sending typed mobile numbers (it also stops
            // its page-view beacon), so ak-beacon.js sends the same page-view beacon (site key, visitor id, ref, URL).
            return '<script src="' . e($c['url'] . '/connector/ak-connect.js') . '" data-site-key="' . e($c['key']) . '" data-no-beacon="1" defer></script>'
                . '<script src="' . e(asset('js/ak-beacon.js')) . '" data-site-key="' . e($c['key']) . '" data-master="' . e($c['url']) . '" defer></script>';
        } catch (Throwable) {
            return '';
        }
    }

    /** Extra CSP source for pages with a strict policy (index.php): ' https://earn.akdwk.in' when connected, else ''. */
    public static function cspSource(): string
    {
        try {
            if (!self::enabled()) {
                return '';
            }
            $p = parse_url(self::config()['url']);
            return isset($p['host']) ? ' https://' . $p['host'] . (isset($p['port']) ? ':' . (int) $p['port'] : '') : '';
        } catch (Throwable) {
            return '';
        }
    }

    /** Partner code of the current visitor (?ref=, hidden form field ak_ref, cookie ak_ref). */
    public static function visitorRef(): string
    {
        $r = $_GET['ref'] ?? $_POST['ak_ref'] ?? $_COOKIE['ak_ref'] ?? '';
        return self::cleanRef(is_string($r) ? $r : '');
    }

    public static function visitorId(): string
    {
        $v = $_POST['ak_vid'] ?? $_COOKIE['ak_vid'] ?? '';
        $v = is_string($v) ? strtolower($v) : '';
        return preg_match('/^[a-f0-9]{32}$/', $v) ? $v : '';
    }

    public static function cleanRef(string $r): string
    {
        return strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $r), 0, 20));
    }

    /** 10-digit Indian mobile ('' when not one). */
    public static function mobile(?string $raw): string
    {
        $d = (string) preg_replace('/\D+/', '', (string) $raw);
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            $d = substr($d, 2);
        } elseif (strlen($d) === 11 && $d[0] === '0') {
            $d = substr($d, 1);
        }
        return preg_match('/^[6-9]\d{9}$/', $d) ? $d : '';
    }

    /** Low-level signed POST. Never throws. @return array decoded JSON or ['status' => 'error', 'message' => …] */
    public static function request(string $path, array $payload, bool $queueOnFail = true): array
    {
        $c = self::config();
        if ($c['key'] === '' || $c['secret'] === '') {
            return ['status' => 'error', 'message' => 'not configured'];
        }
        try {
            $payload = ['site_key' => $c['key']] + $payload;
            $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $ts = (string) time();
            $nonce = bin2hex(random_bytes(12));
            $sig = hash_hmac('sha256', $ts . "\n" . $nonce . "\n" . $body, $c['secret']);
            $r = Http::request('POST', $c['url'] . $path, [
                'Content-Type: application/json', 'Accept: application/json',
                'X-AK-Key: ' . $c['key'], 'X-AK-Timestamp: ' . $ts, 'X-AK-Nonce: ' . $nonce, 'X-AK-Signature: ' . $sig,
                'User-Agent: AK-Connect-KrishnaCloudTV/1.0',
            ], $body, 6, null, false);
            $code = (int) $r['status'];
            $json = json_decode((string) $r['body'], true);
            if (!is_array($json)) {
                $json = ['status' => 'error', 'message' => $r['error'] ?: ('HTTP ' . $code)];
            }
            if ($queueOnFail && ($code === 0 || $code >= 500 || $code === 429)) {
                self::enqueue($path, $payload);
                $json['queued'] = true;
            }
            return $json;
        } catch (Throwable $e) {
            Logger::error('AK Earn request failed: ' . $e->getMessage());
            return ['status' => 'error', 'message' => 'exception'];
        }
    }

    private static function enqueue(string $path, array $payload): void
    {
        $q = self::queue();
        $q[] = ['path' => $path, 'payload' => $payload, 'at' => time()];
        Settings::setPlatform(self::QUEUE_KEY, json_encode(array_slice($q, -self::QUEUE_MAX), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Settings::flush();
    }

    public static function queue(): array
    {
        $q = json_decode((string) Settings::platform(self::QUEUE_KEY, '[]'), true);
        return is_array($q) ? $q : [];
    }

    /** Retry queued requests (AkEarnTask, the admin page, and once per request before a new event). Returns sent count. */
    public static function flushQueue(int $max = 50): int
    {
        $q = self::queue();
        if (!$q || !self::enabled()) {
            return 0;
        }
        Settings::setPlatform(self::QUEUE_KEY, '[]');
        Settings::flush();
        $sent = 0;
        $keep = [];
        foreach ($q as $i => $item) {
            if (!is_array($item) || time() - (int) ($item['at'] ?? 0) > self::QUEUE_DAYS * 86400) {
                continue;
            }
            if ($i >= $max) {
                $keep[] = $item;
                continue;
            }
            $r = self::request((string) $item['path'], (array) $item['payload'], true); // re-queues itself on failure
            if (empty($r['queued'])) {
                $sent++;
                self::log((array) $item['payload'], $r);
            }
        }
        if ($keep) {
            Settings::setPlatform(self::QUEUE_KEY, json_encode(array_merge($keep, self::queue()), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            Settings::flush();
        }
        return $sent;
    }

    /**
     * Send one event. $data: order_id, customer_name, customer_mobile, product_code, amount, meta, ref_code, visitor_id.
     * ref / visitor default to the current visitor's cookies. Never throws.
     */
    public static function event(string $type, string $eventId, array $data = []): array
    {
        try {
            if (!self::enabled()) {
                return ['status' => 'skipped'];
            }
            if (!self::$flushed) {
                self::$flushed = true;
                self::flushQueue(20);
            }
            $meta = is_array($data['meta'] ?? null) ? array_filter($data['meta'], static fn ($v) => $v !== null && $v !== '') : [];
            $vid = (string) ($data['visitor_id'] ?? self::visitorId());
            if ($vid !== '' && !isset($meta['visitor_id'])) {
                $meta['visitor_id'] = $vid;
            }
            $payload = [
                'event_id' => substr($eventId, 0, 100),
                'type' => $type,
                'ref_code' => self::cleanRef((string) ($data['ref_code'] ?? self::visitorRef())),
                'occurred_at' => date('c'),
                'meta' => $meta ?: new stdClass(),
            ];
            foreach (['order_id', 'customer_name', 'customer_mobile', 'product_code', 'amount'] as $f) {
                if (isset($data[$f]) && $data[$f] !== '') {
                    $payload[$f] = $data[$f];
                }
            }
            $r = self::request('/api/v1/events', $payload);
            self::log($payload, $r);
            return $r;
        } catch (Throwable $e) {
            Logger::error('AK Earn event failed: ' . $e->getMessage());
            return ['status' => 'error', 'message' => 'exception'];
        }
    }

    /** Recent events for the admin page (no secrets, mobiles masked). */
    private static function log(array $payload, array $r): void
    {
        if (!isset($payload['event_id'])) {
            return;
        }
        $log = self::history();
        $m = (string) ($payload['customer_mobile'] ?? '');
        array_unshift($log, [
            'at' => now(), 'type' => (string) $payload['type'], 'event_id' => (string) $payload['event_id'],
            'ref' => (string) ($payload['ref_code'] ?? ''), 'amount' => $payload['amount'] ?? null,
            'mobile' => $m !== '' ? substr($m, 0, 2) . '••••' . substr($m, -4) : '',
            'status' => !empty($r['queued']) ? 'queued' : (string) ($r['results'][0]['status'] ?? $r['status'] ?? 'error'),
            'error' => mb_substr((string) ($r['results'][0]['error'] ?? (($r['status'] ?? '') === 'error' ? ($r['message'] ?? '') : '')), 0, 160),
        ]);
        Settings::setPlatform(self::LOG_KEY, json_encode(array_slice($log, 0, 50), JSON_UNESCAPED_UNICODE));
        Settings::flush();
    }

    public static function history(): array
    {
        $l = json_decode((string) Settings::platform(self::LOG_KEY, '[]'), true);
        return is_array($l) ? $l : [];
    }

    /** Harmless server-side test event (type visit: no customer, no money) for the AK Earn connection check. */
    public static function testEvent(): array
    {
        return self::event('visit', 'visit-test-' . bin2hex(random_bytes(6)), ['meta' => ['page' => 'admin connection test'], 'ref_code' => '', 'visitor_id' => '']);
    }

    public static function ping(): array
    {
        return self::request('/api/v1/ping', ['ping' => true], false);
    }

    // ---- business events ------------------------------------------------------------------------------------

    /** Public sign-up form submitted: a lead with the visitor's partner code. */
    public static function trackLead(string $name, string $mobile, ?string $productCode, string $note, string $ref = '', string $vid = ''): array
    {
        $m = self::mobile($mobile);
        if ($m === '' || !self::shareContact()) {
            return ['status' => 'skipped']; // AK Earn requires the mobile for a lead (2.10.9: not shared by default)
        }
        return self::event('lead', 'lead-' . md5($m . '|' . $productCode . '|' . date('Y-m-d')), [
            'customer_name' => $name, 'customer_mobile' => $m, 'product_code' => $productCode, 'meta' => ['note' => $note],
            'ref_code' => $ref, 'visitor_id' => $vid,
        ]);
    }

    /** Customer account created. */
    public static function trackSignup(string $name, string $mobile, ?string $email, string $ref = '', string $vid = '', int $signupId = 0): array
    {
        if (!self::shareContact()) {
            // 2.10.9: no name / mobile / e-mail; the event id is the sign-up number, not the mobile.
            return self::event('signup', 'signup-s' . $signupId, ['ref_code' => $ref, 'visitor_id' => $vid]);
        }
        $m = self::mobile($mobile);
        return self::event('signup', 'signup-' . ($m !== '' ? $m : md5((string) $email)), [
            'customer_name' => $name, 'customer_mobile' => $m, 'meta' => ['email' => $email], 'ref_code' => $ref, 'visitor_id' => $vid,
        ]);
    }

    public static function planCode(?int $planId): ?string
    {
        return $planId ? 'plan-' . $planId : null;
    }

    /** Invoice → [order id, amount, product code, name, mobile, hotel id]. */
    private static function invoiceData(int $invoiceId): ?array
    {
        $inv = Billing::find($invoiceId);
        if (!$inv) {
            return null;
        }
        $bill = json_decode((string) ($inv['bill_to'] ?? ''), true) ?: [];
        $planId = $inv['plan_name'] ? DB::value('SELECT id FROM plans WHERE name = :n', ['n' => $inv['plan_name']]) : null;
        if (!$planId && $inv['hotel_id']) {
            $planId = DB::value('SELECT plan_id FROM hotels WHERE id = :id', ['id' => $inv['hotel_id']]);
        }
        $d = [
            'inv' => $inv,
            'order_id' => (string) $inv['number'],
            'amount' => round((float) $inv['total'], 2),
            'product_code' => self::planCode($planId ? (int) $planId : null),
        ];
        if (self::shareContact()) {
            $d['customer_name'] = (string) (($bill['name'] ?? '') ?: $inv['hotel_name']);
            $d['customer_mobile'] = self::mobile((string) (($bill['phone'] ?? '') ?: ($inv['contact_phone'] ?? '')));
        }
        // 2.10.9 the partner code / visitor id saved at sign-up, so AK Earn can credit the partner without the mobile.
        $s = $inv['hotel_id'] ? DB::one('SELECT ak_ref, ak_vid FROM signups WHERE hotel_id = :h ORDER BY id LIMIT 1', ['h' => $inv['hotel_id']]) : null;
        if ($s && (string) $s['ak_ref'] !== '') {
            $d['ref_code'] = (string) $s['ak_ref'];
            $d['visitor_id'] = (string) ($s['ak_vid'] ?? '');
        }
        return $d;
    }

    /** Invoice created (not paid yet). */
    public static function invoiceCreated(int $invoiceId): void
    {
        try {
            if (self::$holdInvoice || !self::enabled() || !($d = self::invoiceData($invoiceId)) || $d['amount'] <= 0 || strtoupper((string) $d['inv']['currency']) !== 'INR') {
                return;
            }
            unset($d['inv']);
            self::event('order_created', 'order_created-' . $d['order_id'], $d + ['ref_code' => '', 'visitor_id' => '']);
        } catch (Throwable $e) {
            Logger::error('AK Earn invoiceCreated: ' . $e->getMessage());
        }
    }

    /** Invoice paid: the customer's first paid invoice = payment_success, later ones = renewal. */
    public static function invoicePaid(int $invoiceId): void
    {
        try {
            if (!self::enabled() || !($d = self::invoiceData($invoiceId)) || $d['inv']['status'] !== 'paid' || $d['amount'] <= 0
                || strtoupper((string) $d['inv']['currency']) !== 'INR') {
                return;
            }
            $hid = (int) ($d['inv']['hotel_id'] ?? 0);
            $earlier = $hid ? (int) DB::value("SELECT COUNT(*) FROM invoices WHERE hotel_id = :h AND status = 'paid' AND id <> :id AND (paid_at < :p OR (paid_at = :p2 AND id < :id2))",
                ['h' => $hid, 'id' => $invoiceId, 'p' => $d['inv']['paid_at'], 'p2' => $d['inv']['paid_at'], 'id2' => $invoiceId]) : 0;
            $type = $earlier > 0 ? 'renewal' : 'payment_success';
            unset($d['inv']);
            self::event($type, $type . '-' . $d['order_id'], $d + ['ref_code' => '', 'visitor_id' => '']);
        } catch (Throwable $e) {
            Logger::error('AK Earn invoicePaid: ' . $e->getMessage());
        }
    }

    /** Unpaid invoice cancelled. */
    public static function invoiceCancelled(int $invoiceId, string $reason = 'invoice cancelled'): void
    {
        try {
            if (!self::enabled() || !($d = self::invoiceData($invoiceId))) {
                return;
            }
            self::event('cancel', 'cancel-' . $d['order_id'], ['order_id' => $d['order_id'], 'meta' => ['reason' => $reason], 'ref_code' => '', 'visitor_id' => '']);
        } catch (Throwable $e) {
            Logger::error('AK Earn invoiceCancelled: ' . $e->getMessage());
        }
    }

    // 2.10.9: the TV app download is no longer sent to AK Earn as a "visit" (it would count as a partner visit and lower
    // the conversion rate). It is measured by GA4 / Meta instead (core/AdTracking.php). See docs/modules/ad_tracking.md
    // for the event type AK Earn would need.

    /** Plans as AK Earn products. */
    public static function products(): array
    {
        $out = [];
        foreach (DB::all('SELECT id, name, description, price_per_tv_month, is_active FROM plans ORDER BY id') as $p) {
            $out[] = [
                'code' => self::planCode((int) $p['id']), 'name' => (string) $p['name'],
                'price' => round((float) $p['price_per_tv_month'], 2), 'renewal_price' => round((float) $p['price_per_tv_month'], 2),
                'billing' => 'monthly',
                'description' => mb_substr(trim((string) $p['description']) . ' (price per TV per month)', 0, 500),
                'url' => base_url('signup.php'),
                'status' => (int) $p['is_active'] ? 'active' : 'inactive',
            ];
        }
        return $out;
    }

    /** Sync plans → products. Never throws. */
    public static function syncProducts(): array
    {
        try {
            if (!self::enabled()) {
                return ['status' => 'skipped'];
            }
            $p = self::products();
            return $p ? self::request('/api/v1/products', ['products' => $p], false) : ['status' => 'ok', 'synced' => 0];
        } catch (Throwable $e) {
            Logger::error('AK Earn syncProducts: ' . $e->getMessage());
            return ['status' => 'error', 'message' => 'exception'];
        }
    }
}
