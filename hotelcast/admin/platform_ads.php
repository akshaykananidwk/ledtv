<?php
/**
 * Super Admin console → Ad tracking (2.10.9, core/AdTracking.php, docs/modules/ad_tracking.md): Google Analytics 4,
 * Meta Pixel and Google Ads. Every platform is off while its field is empty. Browser tags load only after cookie
 * consent; plan payments are sent from the server when an invoice is marked paid. Secrets are never shown again.
 */
declare(strict_types=1);
require __DIR__ . '/../core/bootstrap.php';
require_once __DIR__ . '/partials/panel_ui.php';

$user = Auth::require('platform.manage');
ActivityLog::$platformScope = true;
Csrf::check();

if (is_post()) {
    $op = req_str('op', $_POST, 20);
    if ($op === 'settings') {
        $errors = AdTracking::saveConfig([
            'ga4_id' => req_str('ga4_id', $_POST, 40), 'ga4_secret' => req_str('ga4_secret', $_POST, 400),
            'meta_pixel' => req_str('meta_pixel', $_POST, 40), 'meta_token' => req_str('meta_token', $_POST, 400),
            'gads_id' => req_str('gads_id', $_POST, 40), 'gads_label' => req_str('gads_label', $_POST, 80),
            'clear_ga4_secret' => !empty($_POST['clear_ga4_secret']), 'clear_meta_token' => !empty($_POST['clear_meta_token']),
        ]);
        $errors ? flash_errors($errors) : flash('success', __('Ad tracking settings saved.'));
    } elseif ($op === 'retry') {
        flash('success', __(':n payment(s) sent.', ['n' => AdTracking::retry(100)]));
    }
    redirect(admin_url('platform_ads.php'));
}

$c = AdTracking::config();
$server = AdTracking::serverChannels();
$state = static fn (bool $on): string => $on ? '<span class="badge text-bg-success">' . e(__('On')) . '</span>' : '<span class="badge text-bg-secondary">' . e(__('Off')) . '</span>';
$pageTitle = __('Ad tracking');
$activeNav = 'platform_ads';
require __DIR__ . '/partials/header.php';
?>
<div class="page-head">
  <div><h1><i class="bi bi-bullseye"></i> <?= e(__('Ad tracking')) ?></h1>
    <p class="lead-sm"><?= e(__('Measure your Google and Meta ads. Each platform is off while its field is empty. Google and Meta scripts load on the public pages only after the visitor accepts cookies. No name, phone, e-mail or guest data is ever sent.')) ?></p></div>
</div>
<div class="row g-3">
  <div class="col-lg-6">
    <form method="post" class="card" autocomplete="off"><div class="card-header"><i class="bi bi-sliders"></i> <?= e(__('Settings')) ?></div><div class="card-body row g-3">
      <?= Csrf::field() ?><input type="hidden" name="op" value="settings">
      <div class="col-12"><h2 class="h6 mb-0">Google Analytics 4 <?= $state(AdTracking::ga4()) ?></h2></div>
      <div class="col-sm-6"><label class="form-label" for="ga4_id"><?= e(__('Measurement ID')) ?></label><input class="form-control mono" id="ga4_id" name="ga4_id" maxlength="40" value="<?= e($c['ga4_id']) ?>" placeholder="G-XXXXXXXXXX"></div>
      <div class="col-sm-6"><label class="form-label" for="ga4_secret"><?= e(__('API secret')) ?></label><input class="form-control mono" type="password" id="ga4_secret" name="ga4_secret" maxlength="400" autocomplete="new-password" placeholder="<?= e($c['ga4_secret'] !== '' ? __('saved — leave empty to keep') : '') ?>">
        <?php if ($c['ga4_secret'] !== ''): ?><div class="form-check small mt-1"><input class="form-check-input" type="checkbox" id="clear_ga4_secret" name="clear_ga4_secret" value="1"><label class="form-check-label" for="clear_ga4_secret"><?= e(__('Remove the saved secret')) ?></label></div><?php endif; ?></div>
      <div class="col-12 small text-muted"><?= e(__('GA4 → Admin → Data streams → your web stream. The API secret (Measurement Protocol API secrets) is needed to send plan payments from the server.')) ?></div>

      <div class="col-12"><hr class="my-1"><h2 class="h6 mb-0">Meta Pixel <?= $state(AdTracking::meta()) ?></h2></div>
      <div class="col-sm-6"><label class="form-label" for="meta_pixel"><?= e(__('Pixel ID')) ?></label><input class="form-control mono" id="meta_pixel" name="meta_pixel" maxlength="40" inputmode="numeric" value="<?= e($c['meta_pixel']) ?>" placeholder="123456789012345"></div>
      <div class="col-sm-6"><label class="form-label" for="meta_token"><?= e(__('Conversions API token (optional)')) ?></label><input class="form-control mono" type="password" id="meta_token" name="meta_token" maxlength="400" autocomplete="new-password" placeholder="<?= e($c['meta_token'] !== '' ? __('saved — leave empty to keep') : '') ?>">
        <?php if ($c['meta_token'] !== ''): ?><div class="form-check small mt-1"><input class="form-check-input" type="checkbox" id="clear_meta_token" name="clear_meta_token" value="1"><label class="form-check-label" for="clear_meta_token"><?= e(__('Remove the saved token')) ?></label></div><?php endif; ?></div>
      <div class="col-12 small text-muted"><?= e(__('Events Manager → your pixel → Settings. Without the Conversions API token, Meta gets the browser events but not the plan payments.')) ?></div>

      <div class="col-12"><hr class="my-1"><h2 class="h6 mb-0">Google Ads <?= $state(AdTracking::gads()) ?></h2></div>
      <div class="col-sm-6"><label class="form-label" for="gads_id"><?= e(__('Conversion ID')) ?></label><input class="form-control mono" id="gads_id" name="gads_id" maxlength="40" value="<?= e($c['gads_id']) ?>" placeholder="AW-123456789"></div>
      <div class="col-sm-6"><label class="form-label" for="gads_label"><?= e(__('Conversion label')) ?></label><input class="form-control mono" id="gads_label" name="gads_label" maxlength="80" value="<?= e($c['gads_label']) ?>" placeholder="AbC-D_efG-h12_34-567"></div>
      <div class="col-12 small text-muted"><?= e(__('Google Ads → Goals → Conversions → your sign-up conversion → Tag setup → "Use Google tag". This label is used for registrations. For plan payments, import the GA4 "purchase" key event into Google Ads.')) ?></div>
      <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> <?= e(__('Save')) ?></button></div>
    </div></form>
  </div>
  <div class="col-lg-6">
    <div class="card"><div class="card-header"><i class="bi bi-diagram-3"></i> <?= e(__('What is measured')) ?></div>
      <div class="table-responsive"><table class="table table-sm table-hc mb-0 small">
        <thead><tr><th><?= e(__('Event')) ?></th><th>GA4</th><th>Meta</th><th>Google Ads</th></tr></thead>
        <tbody>
          <tr><td><?= e(__('Registration (sign-up form accepted)')) ?></td><td class="mono">sign_up</td><td class="mono">CompleteRegistration</td><td><?= e(__('conversion (label)')) ?></td></tr>
          <tr><td><?= e(__('TV app download click')) ?></td><td class="mono">tv_app_download</td><td class="mono">TvAppDownload</td><td>—</td></tr>
          <tr><td><?= e(__('WhatsApp button click')) ?></td><td class="mono">whatsapp_click</td><td class="mono">Contact</td><td>—</td></tr>
          <tr><td><?= e(__('Call button click')) ?></td><td class="mono">call_click</td><td class="mono">Contact</td><td>—</td></tr>
          <tr><td><?= e(__('Plan payment (invoice marked paid, from the server, once per invoice number, value in INR before GST)')) ?></td><td class="mono">purchase<?= in_array('ga4', $server, true) ? '' : ' <span class="badge text-bg-secondary">' . e(__('needs API secret')) . '</span>' ?></td><td class="mono">Purchase<?= in_array('meta', $server, true) ? '' : ' <span class="badge text-bg-secondary">' . e(__('needs token')) . '</span>' ?></td><td><?= e(__('import from GA4')) ?></td></tr>
        </tbody></table></div>
      <div class="card-body small text-muted border-top"><?= e(__('Browser events are sent only after the visitor clicks "Accept all" in the cookie banner. Plan payments are sent only for customers who accepted cookies at sign-up, and carry only the invoice number, the amount before GST and the plan.')) ?></div>
    </div>
    <?php $rows = AdTracking::recent(20); if ($rows): ?>
    <div class="card mt-3"><div class="card-header d-flex align-items-center"><span><i class="bi bi-clock-history"></i> <?= e(__('Plan payments sent')) ?></span>
      <?php if (array_filter($rows, static fn ($r) => in_array($r['status'], ['pending', 'failed'], true))): ?><form method="post" class="ms-auto"><?= Csrf::field() ?><button class="btn btn-sm btn-outline-warning" name="op" value="retry"><i class="bi bi-arrow-repeat"></i> <?= e(__('Retry now')) ?></button></form><?php endif; ?></div>
      <div class="table-responsive"><table class="table table-sm table-hc mb-0 small">
        <thead><tr><th><?= e(__('Invoice')) ?></th><th><?= e(__('Platform')) ?></th><th class="text-end"><?= e(__('Value')) ?></th><th><?= e(__('Status')) ?></th><th><?= e(__('Date')) ?></th></tr></thead>
        <tbody><?php foreach ($rows as $r): ?>
          <tr><td class="mono"><?= e($r['ref']) ?></td><td><?= e($r['channel'] === 'ga4' ? 'GA4' : 'Meta') ?></td><td class="text-end"><?= e(money($r['value'] ?? 0, (string) ($r['currency'] ?: 'INR'))) ?></td>
            <td><span class="badge <?= e(['sent' => 'text-bg-success', 'failed' => 'text-bg-danger', 'skipped' => 'text-bg-secondary'][$r['status']] ?? 'text-bg-warning') ?>"><?= e($r['status']) ?></span><?php if ($r['last_error']): ?><div class="text-muted"><?= e($r['last_error']) ?></div><?php endif; ?></td>
            <td class="text-nowrap"><?= e((string) ($r['sent_at'] ?: $r['created_at'])) ?></td></tr>
        <?php endforeach; ?></tbody></table></div></div>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/partials/footer.php'; ?>
