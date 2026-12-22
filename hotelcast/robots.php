<?php
/**
 * 2.10.8 /robots.txt (rewritten here by .htaccess / tests/router.php): crawlers may read the public pages
 * (home, audience pages, demo, sign-up), not the panels, the API or the TV / guest / download endpoints.
 * Paths follow the installation folder; the sitemap URL is absolute (base_url).
 */
declare(strict_types=1);
require __DIR__ . '/core/bootstrap.php';

$base = rtrim((string) parse_url(base_url(), PHP_URL_PATH), '/') . '/';
$blocked = ['admin/', 'api/', 'install/', 'display/', 'player/', 'g/', 'album/', 'app/', 'advertise/',
    'captcha.php', 'demo_tv.php', 'cron.php'];
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex');
echo "User-agent: *\n";
echo 'Allow: ' . $base . "\n";
foreach ($blocked as $p) {
    echo 'Disallow: ' . $base . $p . "\n";
}
echo "\nSitemap: " . base_url('sitemap.xml') . "\n";
