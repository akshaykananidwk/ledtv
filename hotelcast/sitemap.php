<?php
/**
 * 2.10.8 /sitemap.xml (rewritten here by .htaccess / tests/router.php): every public page in English,
 * Gujarati and Hindi with hreflang links between the language versions (xhtml:link) — the home page,
 * the audience pages (core/Audiences.php) and the public demo when it is on. English has no ?lang
 * (same as the pages' canonical URLs).
 */
declare(strict_types=1);
require __DIR__ . '/core/bootstrap.php';

$langUrl = static fn (string $path, string $lang): string => base_url($path . ($lang !== 'en' ? '?lang=' . $lang : ''));
/** @var array<int, array{0: callable(string): string, 1: string}> $pages url builder per language, priority */
$pages = [[static fn (string $l): string => $langUrl('', $l), '1.0']];
foreach (array_keys(Audiences::ALL) as $slug) {
    $pages[] = [static fn (string $l): string => Audiences::url($slug, $l), '0.8'];
}
if (Demo::publicEnabled()) {
    $pages[] = [static fn (string $l): string => $langUrl('demo.php', $l), '0.5'];
}
$v = json_decode((string) @file_get_contents(HC_ROOT . '/version.json'), true);
$lastmod = is_array($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['date'] ?? '')) ? $v['date'] : date('Y-m-d');
$x = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

header('Content-Type: application/xml; charset=utf-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
foreach ($pages as [$url, $priority]) {
    foreach (array_keys(I18n::LANGUAGES) as $lang) {
        echo "  <url>\n    <loc>" . $x($url($lang)) . "</loc>\n";
        foreach (array_keys(I18n::LANGUAGES) as $alt) {
            echo '    <xhtml:link rel="alternate" hreflang="' . $x($alt) . '" href="' . $x($url($alt)) . "\"/>\n";
        }
        echo '    <xhtml:link rel="alternate" hreflang="x-default" href="' . $x($url('en')) . "\"/>\n";
        echo "    <lastmod>$lastmod</lastmod>\n    <priority>$priority</priority>\n  </url>\n";
    }
}
echo "</urlset>\n";
