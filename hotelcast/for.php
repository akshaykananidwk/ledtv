<?php
/**
 * 2.10.8 landing page per audience: /for/{slug} (.htaccess rewrite; also for.php?a={slug}). Same look,
 * languages (?lang=, cookie, Accept-Language) and AK Earn connector as the home page (index.php). Data and
 * texts: core/Audiences.php. Unknown slug → 404 page (noindex).
 */
declare(strict_types=1);
require __DIR__ . '/core/bootstrap.php';

$loggedIn = false;
if (!empty($_COOKIE['HCSESSID'])) {
    $loggedIn = Auth::user() !== null;
    session_write_close();
}

$lang = Landing::language($_GET, $_COOKIE, (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
AdTracking::capture(); // 2.10.9 utm_* / gclid / fbclid of an ad click (first-party cookie)
I18n::setLang($lang);

$slug = is_string($_GET['a'] ?? null) ? strtolower($_GET['a']) : '';
$aud = Audiences::find($slug);
$brand = Branding::get(0);
$product = $brand['product'];
$nonce = base64_encode(random_bytes(16));
$akSrc = AkEarn::cspSource();
$adCsp = AdTracking::csp(); // 2.10.9 Google / Meta tags (loaded only after cookie consent)
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: private, no-cache');
header('Vary: Cookie, Accept-Language');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'nonce-$nonce'; script-src 'self' 'nonce-$nonce'$akSrc{$adCsp[0]}; font-src 'self'; connect-src 'self'$akSrc{$adCsp[1]}; frame-src 'self'{$adCsp[2]}; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'self'");

if (!$aud) {
    http_response_code(404);
    ?><!DOCTYPE html>
<html lang="<?= e($lang) ?>"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title><?= e(__('Not found')) ?> — <?= e($product) ?></title><link rel="stylesheet" href="<?= e(asset('landing/landing.css')) ?>"></head>
<body><main class="sec"><div class="wrap narrow"><h1><?= e(__('Not found')) ?></h1>
<ul class="ticks"><?php foreach (Audiences::ALL as $s => $a): ?><li><a href="<?= e(Audiences::url($s, $lang)) ?>"><?= e(__($a['name'])) ?></a></li><?php endforeach; ?></ul>
<p><a class="btn btn-primary" href="<?= e(base_url($lang === 'en' ? '' : '?lang=' . $lang)) ?>"><?= e($product) ?></a></p></div></main></body></html>
<?php
    exit;
}

$signup = Signup::enabled();
$trialDays = $signup ? Signup::trialDays() : 0;
$demo = Demo::publicEnabled();
$plans = Landing::plans();
$phone = Landing::phoneLinks($brand['support_phone']);
$email = filter_var($brand['support_email'], FILTER_VALIDATE_EMAIL) ? $brand['support_email'] : '';
$hasContact = $phone['tel'] || $email !== '';
$canonical = Audiences::url($slug, $lang);
$waUrl = Landing::whatsappUrl($brand['support_phone'], __($aud['name']), $canonical, $product); // 2.10.10
$home = base_url($lang === 'en' ? '' : '?lang=' . $lang);
$dashboardUrl = admin_url('');
$loginUrl = admin_url('login.php');
$signupUrl = base_url('signup.php' . ($lang !== 'en' ? '?lang=' . $lang : ''));
$demoUrl = base_url('demo.php' . ($lang !== 'en' ? '?lang=' . $lang : ''));
$appRelease = AppReleases::publicLatest();
$appUrl = base_url('app/');
$accent = $brand['color'];
$prices = array_values(array_filter(array_map(static fn ($p) => $p['price'], $plans), static fn ($v) => $v > 0));
[$shotFile, $shotW, $shotH, $shotAlt, $shotCaption, $frame] = $aud['shot'];
$shotUrl = asset('landing/for/' . $shotFile);
$shotAbs = base_url('assets/landing/for/' . $shotFile); // og:image / JSON-LD: without the ?v= cache buster

$title = __($aud['title']) . ' — ' . $product;
$description = __($aud['description']);
$faq = $aud['faq'];
if ($signup) {
    $faq[] = ['Can I try it for free?', 'Yes. Start a :days-day free trial online — no payment details needed. Your screens and content are kept when you choose a plan.', ['days' => $trialDays]];
}
$jsonLd = [
    '@context' => 'https://schema.org',
    '@graph' => [
        ['@type' => 'WebPage', 'name' => $title, 'description' => $description, 'url' => $canonical, 'inLanguage' => $lang,
            'primaryImageOfPage' => ['@type' => 'ImageObject', 'url' => $shotAbs, 'width' => $shotW, 'height' => $shotH],
            'about' => ['@type' => 'SoftwareApplication', 'name' => $product, 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Android TV, Fire OS, Web', 'url' => base_url()]
                + ($prices ? ['offers' => ['@type' => 'AggregateOffer', 'lowPrice' => number_format(min($prices), 2, '.', ''), 'highPrice' => number_format(max($prices), 2, '.', ''),
                    'priceCurrency' => strtoupper(substr((string) Settings::platform('billing_currency', 'INR'), 0, 3))]] : [])],
        ['@type' => 'BreadcrumbList', 'itemListElement' => [
            ['@type' => 'ListItem', 'position' => 1, 'name' => $product, 'item' => $home],
            ['@type' => 'ListItem', 'position' => 2, 'name' => __($aud['name']), 'item' => $canonical],
        ]],
        ['@type' => 'FAQPage', 'mainEntity' => array_map(static fn ($qa) => ['@type' => 'Question', 'name' => __($qa[0]),
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => __($qa[1], $qa[2] ?? [])]], $faq)],
    ],
];

/** Call to action buttons (same rules as the home page). */
$cta = static function (string $extra = '') use ($loggedIn, $signup, $signupUrl, $loginUrl, $dashboardUrl, $demo, $demoUrl): void {
    if ($loggedIn) {
        echo '<a class="btn btn-primary' . $extra . '" href="' . e($dashboardUrl) . '"><i class="bi bi-speedometer2" aria-hidden="true"></i> ' . e(__('Go to dashboard')) . '</a>';
    } elseif ($signup) {
        echo '<a class="btn btn-primary' . $extra . '" href="' . e($signupUrl) . '"><i class="bi bi-person-plus" aria-hidden="true"></i> ' . e(__('Register now')) . '</a>';
    }
    if ($demo) {
        echo '<a class="btn btn-ghost' . $extra . '" href="' . e($demoUrl) . '"><i class="bi bi-play-circle" aria-hidden="true"></i> ' . e(__('Watch live demo')) . '</a>';
    }
    if (!$loggedIn) {
        echo '<a class="btn btn-outline' . $extra . '" href="' . e($loginUrl) . '"><i class="bi bi-box-arrow-in-right" aria-hidden="true"></i> ' . e(__('Login')) . '</a>';
    }
};
$langUrl = static fn (string $code): string => Audiences::url($slug, $code);
?><!DOCTYPE html>
<html lang="<?= e($lang) ?>" class="lang-<?= e($lang) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($description) ?>">
<meta name="robots" content="index, follow">
<meta name="theme-color" content="<?= e($accent) ?>">
<link rel="canonical" href="<?= e($canonical) ?>">
<?php foreach (I18n::LANGUAGES as $code => $_): ?>
<link rel="alternate" hreflang="<?= e($code) ?>" href="<?= e(Audiences::url($slug, $code)) ?>">
<?php endforeach; ?>
<link rel="alternate" hreflang="x-default" href="<?= e(Audiences::url($slug)) ?>">
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e($product) ?>">
<meta property="og:title" content="<?= e($title) ?>">
<meta property="og:description" content="<?= e($description) ?>">
<meta property="og:url" content="<?= e($canonical) ?>">
<meta property="og:image" content="<?= e($shotAbs) ?>">
<meta property="og:image:width" content="<?= (int) $shotW ?>">
<meta property="og:image:height" content="<?= (int) $shotH ?>">
<meta property="og:image:alt" content="<?= e(__($shotAlt)) ?>">
<meta property="og:locale" content="<?= e(['en' => 'en_IN', 'gu' => 'gu_IN', 'hi' => 'hi_IN'][$lang] ?? 'en_IN') ?>">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" type="image/png" sizes="192x192" href="<?= e(admin_url('pwa_icon.php', ['s' => 192])) ?>">
<link rel="apple-touch-icon" href="<?= e(admin_url('pwa_icon.php', ['s' => 180])) ?>">
<link rel="stylesheet" href="<?= e(asset('vendor/bootstrap-icons/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('landing/landing.css')) ?>">
<style nonce="<?= e($nonce) ?>">:root{--brand:<?= e($accent) ?>;--brand-dark:<?= e(Branding::shade($accent, 0.6)) ?>}</style>
<script type="application/ld+json" nonce="<?= e($nonce) ?>"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= e(asset('landing/landing.js')) ?>" defer></script>
</head>
<body class="aud-page">
<a class="skip" href="#main"><?= e(__('Skip to content')) ?></a>

<header class="topbar" id="top">
  <div class="wrap topbar-in">
    <a class="logo" href="<?= e($home) ?>">
      <?php if ($brand['logo_url']): ?><img src="<?= e($brand['logo_url']) ?>" alt="" height="36"><?php else: ?><span class="logo-mark" aria-hidden="true"><i class="bi bi-tv"></i></span><?php endif; ?>
      <span class="logo-text"><?= e($product) ?></span>
    </a>
    <button class="menu-btn" type="button" aria-expanded="false" aria-controls="sitenav" aria-label="<?= e(__('Menu')) ?>">
      <i class="bi bi-list" aria-hidden="true"></i>
    </button>
    <nav class="sitenav" id="sitenav" aria-label="<?= e(__('Main')) ?>">
      <ul class="navlinks">
        <li><a href="#show"><?= e(__('Features')) ?></a></li>
        <li><a href="#how"><?= e(__('How it works')) ?></a></li>
        <li><a href="<?= e($home) ?>#plans"><?= e(__('Plans')) ?></a></li>
        <li><a href="#faq"><?= e(__('FAQ')) ?></a></li>
      </ul>
      <div class="langs" role="group" aria-label="<?= e(__('Language')) ?>">
        <?php foreach (I18n::LANGUAGES as $code => $name): ?>
          <a href="<?= e($langUrl($code)) ?>" hreflang="<?= e($code) ?>" lang="<?= e($code) ?>"<?= $code === $lang ? ' aria-current="true" class="on"' : '' ?>><?= e($name) ?></a>
        <?php endforeach; ?>
      </div>
      <div class="navcta">
        <?php if ($loggedIn): ?>
          <a class="btn btn-primary btn-sm" href="<?= e($dashboardUrl) ?>"><?= e(__('Go to dashboard')) ?></a>
        <?php else: ?>
          <a class="btn btn-outline btn-sm" href="<?= e($loginUrl) ?>"><?= e(__('Login')) ?></a>
          <?php if ($signup): ?><a class="btn btn-primary btn-sm" href="<?= e($signupUrl) ?>"><i class="bi bi-person-plus" aria-hidden="true"></i> <?= e(__('Register')) ?></a><?php endif; ?>
        <?php endif; ?>
      </div>
    </nav>
  </div>
</header>

<main id="main" class="<?= e($aud['color']) ?>">
<section class="hero aud-hero" aria-labelledby="hero-title">
  <div class="blob b1" aria-hidden="true"></div><div class="blob b2" aria-hidden="true"></div>
  <div class="wrap hero-in<?= $frame === 'phone' ? ' aud-phone-in' : '' ?>">
    <div class="hero-copy">
      <nav class="crumbs" aria-label="<?= e(__('Breadcrumb')) ?>"><a href="<?= e($home) ?>"><?= e($product) ?></a> <i class="bi bi-chevron-right" aria-hidden="true"></i> <span aria-current="page"><?= e(__($aud['name'])) ?></span></nav>
      <p class="eyebrow"><i class="bi <?= e($aud['icon']) ?>" aria-hidden="true"></i> <?= e(__($aud['name'])) ?></p>
      <h1 id="hero-title"><?= e(__($aud['h1'])) ?></h1>
      <p class="lead"><?= e(__($aud['lead'])) ?></p>
      <div class="cta-row"><?php $cta(' btn-lg'); ?></div>
      <?php if ($waUrl): ?><div class="cta-row wa-row"><?= Landing::whatsappButton($waUrl, 'btn btn-wa btn-lg', 'waHero') ?></div><?php endif; ?>
      <?php if ($signup && !$loggedIn): ?>
        <p class="note"><i class="bi bi-check-circle-fill" aria-hidden="true"></i> <?= e(__(':days-day free trial · no payment details needed', ['days' => $trialDays])) ?></p>
      <?php endif; ?>
      <?php if ($prices): ?>
        <p class="note aud-price"><i class="bi bi-tag-fill" aria-hidden="true"></i> <?= e(__('From :price per screen / month', ['price' => money(min($prices))])) ?></p>
      <?php endif; ?>
    </div>
    <figure class="aud-shot aud-shot-<?= e($frame) ?>">
      <span class="aud-sample"><?= e(__('Sample screen')) ?></span>
      <div class="aud-frame"><img src="<?= e($shotUrl) ?>" width="<?= (int) $shotW ?>" height="<?= (int) $shotH ?>" alt="<?= e(__($shotAlt)) ?>" fetchpriority="high"></div>
      <?php if ($frame === 'tv'): ?><div class="tv-stand" aria-hidden="true"></div><?php endif; ?>
      <figcaption><?= e(__($shotCaption)) ?></figcaption>
    </figure>
  </div>
</section>

<section class="sec" id="show" aria-labelledby="show-title">
  <div class="wrap">
    <div class="sec-head">
      <p class="kicker"><?= e(__($aud['name'])) ?></p>
      <h2 id="show-title"><?= e(__('What your screens can show')) ?></h2>
    </div>
    <div class="grid g2 aud-feats">
      <?php foreach ($aud['features'] as [$icon, $t, $txt]): ?>
        <article class="card aud-feat reveal">
          <span class="ic"><i class="bi <?= e($icon) ?>" aria-hidden="true"></i></span>
          <div><h3><?= e(__($t)) ?></h3><p><?= e(__($txt)) ?></p></div>
        </article>
      <?php endforeach; ?>
    </div>
    <ul class="aud-apps" aria-label="<?= e(__('Display apps used')) ?>">
      <?php foreach ($aud['apps'] as $a): ?><li><i class="bi bi-check2-circle" aria-hidden="true"></i> <?= e(__($a)) ?></li><?php endforeach; ?>
    </ul>
  </div>
</section>

<section class="sec sec-how" id="how" aria-labelledby="how-title">
  <div class="wrap">
    <div class="sec-head light">
      <p class="kicker"><?= e(__('How it works')) ?></p>
      <h2 id="how-title"><?= e(__('Live on your TV in 5 simple steps')) ?></h2>
      <p><?= e(__('No technician, no cables to change. If you can use WhatsApp, you can use this.')) ?></p>
    </div>
    <ol class="steps">
      <?php foreach (Landing::STEPS as $n => [$icon, $t, $txt]): ?>
        <li class="step reveal">
          <span class="step-n"><?= $n + 1 ?></span>
          <i class="bi <?= e($icon) ?>" aria-hidden="true"></i>
          <h3><?= e(__($t)) ?></h3>
          <p><?= e(__($txt)) ?></p>
        </li>
      <?php endforeach; ?>
    </ol>
    <?php if ($appRelease): ?>
      <p class="aud-dl"><a class="btn btn-ghost" href="<?= e($appUrl) ?>" download><i class="bi bi-android2" aria-hidden="true"></i> <?= e(__('Download the TV app')) ?></a></p>
    <?php endif; ?>
  </div>
</section>

<section class="sec sec-faq" id="faq" aria-labelledby="faq-title">
  <div class="wrap narrow">
    <div class="sec-head">
      <p class="kicker"><?= e(__('FAQ')) ?></p>
      <h2 id="faq-title"><?= e(__('Questions people ask')) ?></h2>
    </div>
    <div class="faq">
      <?php foreach ($faq as $k => $qa): ?>
        <details class="qa"<?= $k === 0 ? ' open' : '' ?>>
          <summary><?= e(__($qa[0])) ?><i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
          <p><?= e(__($qa[1], $qa[2] ?? [])) ?></p>
        </details>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="sec aud-more" aria-labelledby="more-title">
  <div class="wrap">
    <div class="sec-head">
      <h2 id="more-title"><?= e(__('Also made for')) ?></h2>
    </div>
    <div class="grid aud-others">
      <?php foreach (Audiences::ALL as $s => $a): if ($s === $slug) { continue; } ?>
        <a class="card aud-other <?= e($a['color']) ?>" href="<?= e(Audiences::url($s, $lang)) ?>">
          <span class="ic"><i class="bi <?= e($a['icon']) ?>" aria-hidden="true"></i></span>
          <span><?= e(__($a['name'])) ?></span>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="final" id="contact" aria-labelledby="final-title">
  <div class="blob b2" aria-hidden="true"></div>
  <div class="wrap final-in">
    <h2 id="final-title"><?= e(__('Ready to bring your screens to life?')) ?></h2>
    <p><?= e(__('Set up your first TV in 5 minutes. Change what it shows from anywhere, any time.')) ?></p>
    <div class="cta-row center"><?php $cta(' btn-lg'); ?></div>
    <?php if ($waUrl): ?><div class="cta-row center wa-row"><?= Landing::whatsappButton($waUrl, 'btn btn-wa btn-lg', 'waFinal') ?></div><?php endif; ?>
    <?php if ($hasContact): ?>
      <p class="contact-row center">
        <?php if ($phone['whatsapp']): ?><a class="chip chip-wa" href="<?= e($phone['whatsapp']) ?>" rel="noopener" target="_blank"><i class="bi bi-whatsapp" aria-hidden="true"></i> WhatsApp</a><?php endif; ?>
        <?php if ($phone['tel']): ?><a class="chip" href="<?= e($phone['tel']) ?>"><i class="bi bi-telephone" aria-hidden="true"></i> <?= e($brand['support_phone']) ?></a><?php endif; ?>
        <?php if ($email !== ''): ?><a class="chip" href="mailto:<?= e($email) ?>"><i class="bi bi-envelope" aria-hidden="true"></i> <?= e($email) ?></a><?php endif; ?>
      </p>
    <?php endif; ?>
  </div>
</section>
</main>

<footer class="foot">
  <div class="wrap foot-in">
    <div>
      <div class="logo foot-logo"><span class="logo-mark" aria-hidden="true"><i class="bi bi-tv"></i></span><span class="logo-text"><?= e($product) ?></span></div>
      <p><?= e(__('Digital signage & TV management for every business')) ?></p>
    </div>
    <nav aria-label="<?= e(__('Footer')) ?>">
      <ul>
        <li><a href="<?= e($home) ?>"><?= e(__('Home')) ?></a></li>
        <?php foreach (Audiences::ALL as $s => $a): ?><li><a href="<?= e(Audiences::url($s, $lang)) ?>"><?= e(__($a['name'])) ?></a></li><?php endforeach; ?>
        <?php if ($appRelease): ?><li><a href="<?= e($appUrl) ?>"><?= e(__('Download TV app')) ?></a></li><?php endif; ?>
      </ul>
    </nav>
    <div class="langs foot-langs">
      <?php foreach (I18n::LANGUAGES as $code => $name): ?>
        <a href="<?= e($langUrl($code)) ?>" hreflang="<?= e($code) ?>" lang="<?= e($code) ?>"<?= $code === $lang ? ' aria-current="true" class="on"' : '' ?>><?= e($name) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="wrap copy">
    <span>© <?= date('Y') ?> <?= e($product) ?></span>
    <?php if ($cs = AdTracking::settingsLink()): ?><span><?= $cs ?></span><?php endif; ?>
    <?php if (trim($brand['footer']) !== ''): ?><span><?= e($brand['footer']) ?></span><?php endif; ?>
  </div>
</footer>
<a class="totop" href="#top" aria-label="<?= e(__('Back to top')) ?>"><i class="bi bi-arrow-up" aria-hidden="true"></i></a>
<?= AkEarn::scriptTag() ?>
<?= AdTracking::tags() ?>
</body>
</html>
