<?php
/**
 * Super Admin console → AK Earn (2.10.5, core/AkEarn.php, docs/modules/ak_earn.md): connect this site to the AK Earn
 * partner / commission master (site key + secret from AK Earn admin → Sites), test the connection, sync plans as
 * products, retry queued events, see the last events sent. Platform admins only; the secret is never shown again.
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
        $errors = AkEarn::saveConfig(['url' => req_str('ak_url', $_POST, 200), 'key' => req_str('ak_key', $_POST, 100), 'secret' => req_str('ak_secret', $_POST, 200), 'share_contact' => !empty($_POST['ak_share'])]);
        if ($errors) {
            flash_errors($errors);
        } elseif (AkEarn::enabled()) {
            $r = AkEarn::ping();
            ($r['status'] ?? '') === 'ok'
                ? flash('success', __('AK Earn settings saved. Connection OK: :m', ['m' => (string) ($r['message'] ?? 'ok')]))
                : flash('warning', __('AK Earn settings saved, but the connection test failed: :m', ['m' => (string) ($r['message'] ?? 'error')]));
            if (($r['status'] ?? '') === 'ok') {
                AkEarn::syncProducts();
            }
        } else {
            flash('success', __('AK Earn disconnected.'));
        }
    } elseif ($op === 'ping') {
        $r = AkEarn::ping();
        ($r['status'] ?? '') === 'ok'
            ? flash('success', __('Connection OK: :m', ['m' => (string) ($r['message'] ?? 'ok')]))
            : flash('danger', __('Connection failed: :m', ['m' => (string) ($r['message'] ?? 'error')]));
    } elseif ($op === 'testevent') {
        $r = AkEarn::testEvent();
        $st = (string) ($r['results'][0]['status'] ?? $r['status'] ?? 'error');
        in_array($st, ['ok', 'processed', 'duplicate', 'ignored'], true)
            ? flash('success', __('Test event received by AK Earn (:s). Check AK Earn → Sites → this site → Live event log.', ['s' => $st]))
            : flash('danger', __('Test event failed: :m', ['m' => (string) ($r['results'][0]['error'] ?? $r['message'] ?? $st)]));
    } elseif ($op === 'sync') {
        $r = AkEarn::syncProducts();
        ($r['status'] ?? '') === 'ok'
            ? flash('success', __(':n plan(s) sent to AK Earn as products.', ['n' => (int) ($r['synced'] ?? 0)]) . (!empty($r['errors']) ? ' ' . implode(' · ', array_map(static fn ($x) => is_string($x) ? $x : json_encode($x), (array) $r['errors'])) : ''))
            : flash('danger', __('Product sync failed: :m', ['m' => (string) ($r['message'] ?? 'error')]));
    } elseif ($op === 'flush') {
        flash('success', __(':n queued event(s) sent.', ['n' => AkEarn::flushQueue(200)]));
    }
    redirect(admin_url('platform_akearn.php'));
}

$cfg = AkEarn::config();
$on = AkEarn::enabled();
$queued = count(AkEarn::queue());
$pageTitle = __('AK Earn partners');
$activeNav = 'platform_akearn';
require __DIR__ . '/partials/header.php';
?>
<div class="page-head">
  <div><h1><i class="bi bi-people"></i> <?= e(__('AK Earn partners')) ?></h1>
    <p class="lead-sm"><?= e(__('Connect this site to AK Earn: partner referral links, sign-ups, invoices and payments are reported automatically and AK Earn pays the partner commission.')) ?></p></div>
</div>
<div class="row g-3">
  <div class="col-lg-5">
    <form method="post" class="card" id="akSettings" autocomplete="off"><div class="card-header"><i class="bi bi-plug"></i> <?= e(__('Connection')) ?>
      <?= $on ? '<span class="badge text-bg-success ms-1">' . e(__('Connected')) . '</span>' : '<span class="badge text-bg-warning ms-1">' . e(__('Not set up')) . '</span>' ?></div><div class="card-body row g-3">
      <?= Csrf::field() ?><input type="hidden" name="op" value="settings">
      <div class="col-12"><label class="form-label" for="ak_url"><?= e(__('AK Earn URL')) ?></label><input class="form-control mono" id="ak_url" name="ak_url" maxlength="200" value="<?= e($cfg['url']) ?>"></div>
      <div class="col-12"><label class="form-label" for="ak_key"><?= e(__('Site key')) ?></label><input class="form-control mono" id="ak_key" name="ak_key" maxlength="100" value="<?= e($cfg['key']) ?>" placeholder="sk_…"></div>
      <div class="col-12"><label class="form-label" for="ak_secret"><?= e(__('Site secret')) ?></label><input class="form-control mono" type="password" id="ak_secret" name="ak_secret" maxlength="200" autocomplete="new-password" placeholder="<?= e($cfg['secret'] !== '' ? __('saved — leave empty to keep') : '') ?>"></div>
      <div class="col-12 small text-muted"><?= e(__('From AK Earn admin → Sites → this site. The secret stays on the server and is never shown again. Empty site key = disconnect.')) ?></div>
      <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="ak_share" name="ak_share" value="1"<?= AkEarn::shareContact() ? ' checked' : '' ?>>
        <label class="form-check-label" for="ak_share"><?= e(__('Send the customer\'s name, mobile and e-mail to AK Earn')) ?></label></div>
        <div class="small text-muted"><?= e(__('Off (default): no personal data is sent. AK Earn then gets no "lead" event (it needs a mobile), and partners are credited through the partner code saved at sign-up. On: lead events are sent, and AK Earn can also match orders to leads that a salesman added by mobile number.')) ?></div></div>
      <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg"></i> <?= e(__('Save and test')) ?></button></div>
    </div></form>
    <?php if ($on): ?>
    <div class="card mt-3"><div class="card-body d-flex flex-wrap gap-2">
      <form method="post"><?= Csrf::field() ?><button class="btn btn-outline-secondary" name="op" value="ping"><i class="bi bi-activity"></i> <?= e(__('Test connection')) ?></button></form>
      <form method="post"><?= Csrf::field() ?><button class="btn btn-outline-secondary" name="op" value="testevent"><i class="bi bi-send-check"></i> <?= e(__('Send test event')) ?></button></form>
      <form method="post"><?= Csrf::field() ?><button class="btn btn-outline-secondary" name="op" value="sync"><i class="bi bi-box-seam"></i> <?= e(__('Send plans as products')) ?></button></form>
      <?php if ($queued): ?><form method="post"><?= Csrf::field() ?><button class="btn btn-outline-warning" name="op" value="flush"><i class="bi bi-arrow-repeat"></i> <?= e(__('Send :n queued event(s) now', ['n' => $queued])) ?></button></form><?php endif; ?>
    </div></div>
    <?php endif; ?>
  </div>
  <div class="col-lg-7">
    <div class="card"><div class="card-header"><i class="bi bi-diagram-3"></i> <?= e(__('What is reported')) ?></div>
      <ul class="list-group list-group-flush small">
        <li class="list-group-item"><b>lead</b> — <?= e(__('the public sign-up form is sent (with the partner code of the referral link)')) ?><?= AkEarn::shareContact() ? '' : ' <span class="badge text-bg-secondary">' . e(__('off: needs the mobile')) . '</span>' ?></li>
        <li class="list-group-item"><b>signup</b> — <?= e(__('the customer account is created')) ?></li>
        <li class="list-group-item"><b>order_created</b> — <?= e(__('an invoice is created')) ?></li>
        <li class="list-group-item"><b>payment_success</b> — <?= e(__('the customer\'s first invoice is marked paid (creates the commission)')) ?></li>
        <li class="list-group-item"><b>renewal</b> — <?= e(__('later invoices of the same customer are marked paid')) ?></li>
        <li class="list-group-item"><b>cancel</b> — <?= e(__('an unpaid invoice is cancelled')) ?></li>
        <li class="list-group-item small text-muted"><?= e(AkEarn::shareContact() ? __('Events carry the customer\'s name and mobile (and the e-mail on signup).') : __('No name, mobile or e-mail is sent. Invoice events carry the partner code saved at sign-up.')) ?></li>
      </ul></div>
    <?php $hist = AkEarn::history(); if ($hist): ?>
    <div class="card mt-3"><div class="card-header"><i class="bi bi-clock-history"></i> <?= e(__('Last events')) ?></div>
      <div class="table-responsive"><table class="table table-sm mb-0 small" id="akLog"><thead><tr><th><?= e(__('Time')) ?></th><th><?= e(__('Event')) ?></th><th><?= e(__('Partner')) ?></th><th class="text-end"><?= e(__('Amount')) ?></th><th><?= e(__('Status')) ?></th></tr></thead><tbody>
        <?php foreach ($hist as $h): $ok = in_array($h['status'], ['ok', 'processed', 'duplicate', 'ignored'], true); ?>
          <tr><td class="text-nowrap"><?= e(time_ago((string) $h['at'])) ?></td><td><span class="mono"><?= e($h['event_id']) ?></span><?= $h['mobile'] !== '' ? ' <span class="text-muted">' . e($h['mobile']) . '</span>' : '' ?></td>
            <td><?= e($h['ref'] ?: '—') ?></td><td class="text-end"><?= $h['amount'] !== null ? e(money((float) $h['amount'], 'INR')) : '' ?></td>
            <td><span class="badge text-bg-<?= $ok ? 'success' : ($h['status'] === 'queued' ? 'warning' : 'danger') ?>"><?= e($h['status']) ?></span><?= $h['error'] !== '' ? ' <span class="text-danger">' . e($h['error']) . '</span>' : '' ?></td></tr>
        <?php endforeach; ?>
      </tbody></table></div></div>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/partials/footer.php'; ?>
