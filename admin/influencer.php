<?php
/* One consultant: code + links, results, every student they referred (full details), edit / pause / reset password. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

$id = (int) ($_GET['id'] ?? 0);
$inf = influencer_by_id($id);
if (!$inf) { http_response_code(404); page_start('Not found', $me); echo '<section class="cp-card cp-emptystate"><h2>Consultant not found</h2><p class="cp-muted">This consultant may have been removed.</p><a class="cp-btn cp-btn--primary" href="influencers.php">Back to consultants</a></section>'; page_end(); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $do = (string) ($_POST['do'] ?? '');
    if ($do === 'edit') {
        $name = clean_str($_POST['name'] ?? '', 100);
        $email = strtolower(clean_str($_POST['email'] ?? '', 150));
        $phone = preg_replace('/\D/', '', (string) ($_POST['phone'] ?? '')) ?? '';
        if (mb_strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || ($phone !== '' && !preg_match('/^[6-9]\d{9}$/', $phone))) {
            flash('Please check the name, email and mobile number.', 'err');
        } else {
            try {
                db()->prepare('UPDATE influencers SET name = ?, email = ?, phone = ?, platform = ?, handle = ?, notes = ? WHERE id = ?')
                    ->execute([$name, $email, $phone, clean_str($_POST['platform'] ?? '', 60), clean_str($_POST['handle'] ?? '', 120), clean_str($_POST['notes'] ?? '', 500), $id]);
                log_activity(null, 'influencer_edited', $inf['code'], (int) $me['id']);
                flash('Details saved. The referral code stays ' . $inf['code'] . '.');
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') throw $e;
                flash('That email is already used by another consultant.', 'err');
            }
        }
    } elseif ($do === 'toggle') {
        db()->prepare('UPDATE influencers SET active = 1 - active WHERE id = ?')->execute([$id]);
        log_activity(null, $inf['active'] ? 'influencer_paused' : 'influencer_activated', $inf['code'], (int) $me['id']);
        flash($inf['active'] ? 'Paused: their link no longer credits new students and they cannot log in. Students already referred stay credited.' : 'Activated again.');
    } elseif ($do === 'reset_password') {
        $password = 'CBC-' . strtoupper(bin2hex(random_bytes(3))) . random_int(10, 99);
        db()->prepare('UPDATE influencers SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        log_activity(null, 'influencer_password_reset', $inf['code'], (int) $me['id']);
        $_SESSION['inf_new_password'] = [$id, $password];
    } elseif ($do === 'pay_add' || $do === 'pay_edit') {
        [$f, $err] = consultant_payment_input($_POST);
        $pid = (int) ($_POST['pay_id'] ?? 0);
        if ($err) {
            flash($err, 'err');
        } elseif ($do === 'pay_add') {
            db()->prepare('INSERT INTO consultant_payments (influencer_id, amount, paid_on, method, reference, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $f['amount'], $f['paid_on'], $f['method'], $f['reference'], $f['note'], (int) $me['id']]);
            log_activity(null, 'consultant_paid', $inf['code'] . ': ' . inr($f['amount']) . ' paid on ' . $f['paid_on'], (int) $me['id']);
            flash('Recorded ' . inr($f['amount']) . ' paid to ' . $inf['name'] . '. They can see it in their partner panel.');
        } else {
            $st = db()->prepare('UPDATE consultant_payments SET amount = ?, paid_on = ?, method = ?, reference = ?, note = ?, updated_at = NOW() WHERE id = ? AND influencer_id = ?');
            $st->execute([$f['amount'], $f['paid_on'], $f['method'], $f['reference'], $f['note'], $pid, $id]);
            log_activity(null, 'consultant_payment_edited', $inf['code'] . ': payment #' . $pid . ' → ' . inr($f['amount']) . ' on ' . $f['paid_on'], (int) $me['id']);
            flash('Payment updated.');
        }
        redirect('influencer.php?id=' . $id . '#payments');
    } elseif ($do === 'pay_delete') {
        $pid = (int) ($_POST['pay_id'] ?? 0);
        $st = db()->prepare('SELECT amount, paid_on FROM consultant_payments WHERE id = ? AND influencer_id = ?');
        $st->execute([$pid, $id]);
        if ($p = $st->fetch()) {
            db()->prepare('DELETE FROM consultant_payments WHERE id = ? AND influencer_id = ?')->execute([$pid, $id]);
            log_activity(null, 'consultant_payment_deleted', $inf['code'] . ': removed ' . inr((int) $p['amount']) . ' paid on ' . $p['paid_on'], (int) $me['id']);
            flash('Payment removed.');
        }
        redirect('influencer.php?id=' . $id . '#payments');
    }
    redirect('influencer.php?id=' . $id);
}

/* CSV of this influencer's students */
if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare('SELECT * FROM applicants WHERE influencer_id = ? ORDER BY created_at DESC');
    $st->execute([$id]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="referrals-' . $inf['code'] . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Name', 'Mobile', 'Email', 'Programme', 'City', 'State', 'Stage', 'Steps done', 'Fee paid', 'CBCAT score', 'Result', 'Signed up', 'Referral code']);
    $cell = fn($s) => preg_match('/^[=+\-@]/', (string) $s) ? "'" . $s : (string) $s;
    while ($r = $st->fetch()) {
        $d = app_data($r);
        $c = $d['cbcat'] ?? [];
        fputcsv($out, array_map($cell, [$r['name'], $r['phone'], $r['email'], program_short($r['program']), $d['details']['city'] ?? '', $d['details']['state'] ?? '',
            stage_label($r['stage']), $r['steps_done'], !empty($d['fee']['paid']) ? 'Yes' : 'No',
            isset($c['score']) ? $c['score'] . '/' . ($c['total'] ?? 100) : (($c['status'] ?? '') === 'exempt' ? 'Exempt' : ''), $d['result']['decision'] ?? '', $r['created_at'], $r['referral_code']]));
    }
    fclose($out);
    exit;
}

$inf = influencer_by_id($id);
$newPw = null;
if (!empty($_SESSION['inf_new_password']) && $_SESSION['inf_new_password'][0] === $id) { $newPw = $_SESSION['inf_new_password'][1]; }
unset($_SESSION['inf_new_password']);

$links = referral_links($inf['code']);
$s = influencer_stats($id);
$daily = influencer_daily($id, 30);
$pct = fn($a, $b) => $b ? round($a / $b * 100) : 0;
$st = db()->prepare('SELECT * FROM applicants WHERE influencer_id = ? ORDER BY created_at DESC');
$st->execute([$id]);
$students = $st->fetchAll();
// where each student currently is (the step they're on now)
$atStep = array_fill_keys(array_merge(STEP_IDS, ['done', 'disqualified']), 0);
foreach ($students as $r) $atStep[$r['stage']] = ($atStep[$r['stage']] ?? 0) + 1;

page_start($inf['name'], $me);
?>
<p class="cp-crumbs"><a href="influencers.php">← Consultants</a></p>

<?php if ($newPw): ?>
  <div class="cp-flash">
    <b>Login details for <?= h($inf['name']) ?> — copy them now, the password won't be shown again:</b><br>
    Partner panel: <b><?= h(cfg('base_url')) ?>/partner/</b> · Email: <b><?= h($inf['email']) ?></b> · Password: <b class="pt-code" style="font-size:1rem"><?= h($newPw) ?></b><br>
    <small>Share these privately (e.g. on WhatsApp). They can change the password from their Account page.</small>
  </div>
<?php endif; ?>

<section class="cp-card cp-profile">
  <div class="cp-profile-main">
    <span class="cp-avatar cp-avatar--lg"><?= h(initials($inf['name'])) ?></span>
    <div>
      <h1><?= h($inf['name']) ?></h1>
      <p class="cp-muted"><?= h(trim($inf['platform'] . ' ' . $inf['handle']) ?: 'Consultant') ?> · since <?= h(dt($inf['created_at'], 'd M Y')) ?> · last login <?= h(ago($inf['last_login_at'])) ?></p>
      <div class="cp-contact">
        <?php if ($inf['phone']): ?><a class="cp-btn cp-btn--small" href="tel:+91<?= h($inf['phone']) ?>">📞 +91 <?= h($inf['phone']) ?></a><a class="cp-btn cp-btn--small" target="_blank" rel="noopener" href="https://wa.me/91<?= h($inf['phone']) ?>">WhatsApp</a><?php endif; ?>
        <a class="cp-btn cp-btn--small" href="mailto:<?= h($inf['email']) ?>">✉ <?= h($inf['email']) ?></a>
      </div>
    </div>
  </div>
  <div class="cp-profile-side"><?= $inf['active'] ? '<span class="cp-stage cp-stage--done">Active</span>' : '<span class="cp-stage cp-stage--disqualified">Paused</span>' ?></div>
  <div class="pt-linkcard" style="grid-column:1/-1;margin:0">
    <div class="pt-codebox"><small>Referral code (permanent)</small><b class="pt-code"><?= h($inf['code']) ?></b><span>Every link they share carries this code.</span><span>Student discount: <b style="color:#fff"><?= (int) $inf['discount'] ? inr((int) $inf['discount']) . ' off the application fee' : 'none' ?></b> (the consultant chooses this in their panel)</span></div>
    <div class="pt-links">
      <?php foreach (['apply' => 'Apply page link', 'home' => 'Website link'] as $k => $label): ?>
        <div class="pt-link"><label for="l-<?= $k ?>"><b><?= $label ?></b></label>
          <div class="pt-linkrow"><input id="l-<?= $k ?>" readonly value="<?= h($links[$k]) ?>" onclick="this.select()"><button type="button" class="cp-btn" onclick="navigator.clipboard.writeText(document.getElementById('l-<?= $k ?>').value);this.textContent='Copied ✓'">Copy</button></div></div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<section class="cp-kpis">
  <div class="cp-kpi cp-kpi--hero"><small>Students referred</small><b><?= $s['signups'] ?></b><span><?= $s['signups_week'] ?> in the last 7 days</span></div>
  <div class="cp-kpi"><small>Link visitors</small><b><?= $s['visitors'] ?></b><span><?= $pct($s['signups'], $s['visitors']) ?>% signed up</span></div>
  <div class="cp-kpi"><small>Fee paid</small><b><?= $s['paid'] ?></b><span><?= $pct($s['paid'], $s['signups']) ?>% of referrals</span></div>
  <div class="cp-kpi"><small>CBCAT done</small><b><?= $s['tested'] ?></b><span><?= $s['interviewed'] ?> interviewed</span></div>
  <div class="cp-kpi"><small>Offers made</small><b><?= $s['offers'] ?></b><span><?= $pct($s['offers'], $s['signups']) ?>% of referrals</span></div>
</section>

<?php $e = consultant_earnings($id); $t = $e['trip']; ?>
<section class="cp-kpis">
  <div class="cp-kpi cp-kpi--hero"><small>Consultant earnings</small><b><?= inr($e['total']) ?></b><span><?= inr($e['upcoming']) ?> not yet due for release</span></div>
  <div class="cp-kpi"><small>Applications (fee paid)</small><b><?= inr($e['application_total']) ?></b><span><?= (int) $e['applications'] ?> × <?= inr(cfg('consultant.per_application')) ?> · next payout <?= h(date('d M', strtotime($e['next_application_date']))) ?>: <?= inr($e['next_application_amount']) ?></span></div>
  <div class="cp-kpi"><small>Admissions confirmed</small><b><?= inr($e['admission_total']) ?></b><span><?= (int) $e['admissions'] ?> admission<?= $e['admissions'] === 1 ? '' : 's' ?> · released within <?= (int) cfg('consultant.admission_days') ?> days</span></div>
  <div class="cp-kpi"><small><?= h($t['name']) ?></small><b><?= $t['won'] ? '🎉 Won' : (int) $e['applications'] . '/' . (int) $t['applications'] ?></b><span><?= $t['won'] ? 'Both targets reached' : 'applications · ' . (int) $e['admissions'] . '/' . (int) $t['admissions'] . ' admissions' ?></span></div>
</section>
<?php if ($e['lines']): ?>
<section class="cp-card cp-table-wrap" style="margin-bottom:18px">
  <div class="cp-cardhead" style="padding:18px 20px 0"><h2>Payouts owed to <?= h($inf['name']) ?></h2></div>
  <table class="cp-table">
    <thead><tr><th>Student</th><th>For</th><th class="cp-num">Amount</th><th>Earned on</th><th>Release</th></tr></thead>
    <tbody>
    <?php foreach ($e['lines'] as $l): ?>
      <tr><td><?= h($l['student']) ?> <small class="cp-muted"><?= h(program_short($l['program'])) ?></small></td>
        <td><?= $l['type'] === 'admission' ? 'Full admission · ' . h(admission_round_label($l['round'])) : 'Application' ?></td>
        <td class="cp-num"><b><?= inr($l['amount']) ?></b></td><td><?= h(dt($l['at'], 'd M Y')) ?></td>
        <td><?= ($l['type'] === 'admission' ? 'By ' : 'On ') . h(dt($l['release'], 'd M Y')) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>

<?php
  $payments = consultant_payments($id);
  $paid = array_sum(array_map(fn($p) => (int) $p['amount'], $payments));
  $released = $e['total'] - $e['upcoming'];
  $payForm = function (?array $p) use ($inf): string {
      ob_start(); ?>
      <form method="post" class="cp-formgrid" style="margin-top:6px"><?= csrf_field() ?>
        <input type="hidden" name="do" value="<?= $p ? 'pay_edit' : 'pay_add' ?>"><?php if ($p): ?><input type="hidden" name="pay_id" value="<?= (int) $p['id'] ?>"><?php endif; ?>
        <label>Amount paid (₹)<input type="number" name="amount" min="1" step="1" required value="<?= $p ? (int) $p['amount'] : '' ?>" placeholder="e.g. 5000"></label>
        <label>Paid on<input type="date" name="paid_on" required max="<?= date('Y-m-d') ?>" value="<?= h($p['paid_on'] ?? date('Y-m-d')) ?>"></label>
        <label>Method<select name="method"><option value="">—</option><?php foreach (CONSULTANT_PAY_METHODS as $m): ?><option<?= ($p['method'] ?? 'Bank transfer') === $m ? ' selected' : '' ?>><?= h($m) ?></option><?php endforeach; ?></select></label>
        <label>Reference / UTR <small>(optional)</small><input name="reference" maxlength="100" value="<?= h($p['reference'] ?? '') ?>" placeholder="Bank / UPI transaction ID"></label>
        <label class="cp-span">Note <small>(optional — visible to <?= h(explode(' ', $inf['name'])[0]) ?>)</small><input name="note" maxlength="255" value="<?= h($p['note'] ?? '') ?>" placeholder="e.g. Application payouts for November"></label>
        <div class="cp-span"><button class="cp-btn cp-btn--primary"><?= $p ? 'Save changes' : 'Record payment' ?></button></div>
      </form>
      <?php return (string) ob_get_clean();
  };
?>
<section class="cp-card" id="payments" style="margin-bottom:18px">
  <div class="cp-cardhead"><h2>Money paid to <?= h($inf['name']) ?></h2></div>
  <p class="cp-muted cp-cardsub">Record each amount you transfer to their bank account (done outside this site). This is only a record — no money moves from here. The consultant sees the total and every entry in their partner panel.</p>
  <section class="cp-kpis" style="margin:8px 0 14px">
    <div class="cp-kpi cp-kpi--hero"><small>Paid so far</small><b><?= inr($paid) ?></b><span><?= count($payments) ?> payment<?= count($payments) === 1 ? '' : 's' ?> recorded</span></div>
    <div class="cp-kpi"><small>Total earned</small><b><?= inr($e['total']) ?></b><span><?= inr($released) ?> due by today</span></div>
    <div class="cp-kpi"><small>Balance due now</small><b><?= inr(max(0, $released - $paid)) ?></b><span><?= $paid > $released ? inr($paid - $released) . ' paid in advance' : 'earned, release date passed, not yet paid' ?></span></div>
    <div class="cp-kpi"><small>Not yet due</small><b><?= inr($e['upcoming']) ?></b><span>release date not reached yet</span></div>
  </section>
  <details<?= $payments ? '' : ' open' ?>><summary class="cp-btn cp-btn--small" style="display:inline-flex">+ Record a payment</summary><?= $payForm(null) ?></details>
  <div class="cp-table-wrap" style="margin-top:14px">
  <table class="cp-table">
    <thead><tr><th>Paid on</th><th class="cp-num">Amount</th><th>Method</th><th>Reference</th><th>Note</th><th>Recorded</th><th></th></tr></thead>
    <tbody>
    <?php if (!$payments): ?><tr><td colspan="7" class="cp-empty">No payments recorded yet.</td></tr><?php endif; ?>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td><?= h(dt($p['paid_on'], 'd M Y')) ?></td>
        <td class="cp-num"><b><?= inr((int) $p['amount']) ?></b></td>
        <td><?= h($p['method'] ?: '—') ?></td>
        <td><?= h($p['reference'] ?: '—') ?></td>
        <td><small><?= h($p['note']) ?></small></td>
        <td><small class="cp-muted" data-tip="<?= h(dt($p['created_at'])) ?>"><?= h(ago($p['created_at'])) ?><?= $p['updated_at'] ? ' · edited' : '' ?></small></td>
        <td style="white-space:nowrap">
          <button type="button" class="cp-btn cp-btn--small" onclick="var r=document.getElementById('pe-<?= (int) $p['id'] ?>');r.hidden=!r.hidden">Edit</button>
          <form method="post" style="display:inline" onsubmit="return confirm('Remove this payment of <?= h(inr((int) $p['amount'])) ?>? The consultant will no longer see it.')"><?= csrf_field() ?><input type="hidden" name="do" value="pay_delete"><input type="hidden" name="pay_id" value="<?= (int) $p['id'] ?>"><button class="cp-btn cp-btn--small cp-btn--danger">Delete</button></form>
        </td>
      </tr>
      <tr id="pe-<?= (int) $p['id'] ?>" hidden><td colspan="7"><?= $payForm($p) ?></td></tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<section class="cp-row cp-row--2-1">
  <div class="cp-card"><div class="cp-cardhead"><h2>Sign-ups per day</h2></div><p class="cp-muted cp-cardsub">Last 30 days · hover a bar for link visits that day</p>
    <?= chart_columns(array_map(fn($d) => [date('d M', strtotime($d['date'])), $d['signups'], date('D d M', strtotime($d['date'])) . ': ' . $d['signups'] . ' sign-up' . ($d['signups'] === 1 ? '' : 's') . ' · ' . $d['clicks'] . ' link visit' . ($d['clicks'] === 1 ? '' : 's')], $daily), 'Sign-ups per day', 'Sign-ups') ?>
  </div>
  <div class="cp-card"><div class="cp-cardhead"><h2>Manage</h2></div>
    <form method="post" class="cp-form cp-form--tight"><?= csrf_field() ?><input type="hidden" name="do" value="edit">
      <label>Name<input name="name" value="<?= h($inf['name']) ?>" required></label>
      <label>Email (login)<input type="email" name="email" value="<?= h($inf['email']) ?>" required></label>
      <label>Mobile<input name="phone" maxlength="10" value="<?= h($inf['phone']) ?>"></label>
      <label>Platform<input name="platform" value="<?= h($inf['platform']) ?>"></label>
      <label>Handle<input name="handle" value="<?= h($inf['handle']) ?>"></label>
      <label>Notes (internal)<input name="notes" value="<?= h($inf['notes']) ?>"></label>
      <button class="cp-btn cp-btn--primary">Save details</button>
    </form>
    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px">
      <form method="post" onsubmit="return confirm('Create a new password? The old one stops working.')"><?= csrf_field() ?><input type="hidden" name="do" value="reset_password"><button class="cp-btn cp-btn--small">Reset password</button></form>
      <form method="post" onsubmit="return confirm('<?= $inf['active'] ? 'Pause this consultant? Their link will stop crediting new students.' : 'Activate this consultant again?' ?>')"><?= csrf_field() ?><input type="hidden" name="do" value="toggle"><button class="cp-btn cp-btn--small"><?= $inf['active'] ? 'Pause influencer' : 'Activate influencer' ?></button></form>
    </div>
  </div>
</section>

<section class="cp-row cp-row--2">
  <div class="cp-card"><div class="cp-cardhead"><h2>Step-by-step funnel</h2></div><p class="cp-muted cp-cardsub">How many of <?= h($inf['name']) ?>'s students completed each step · click a row to see those students</p>
    <?php
      $fun = [['Opened the link', $s['visitors'], '', null], ['Signed up', $s['signups'], $pct($s['signups'], $s['visitors']) . '% of visitors', "applicants.php?inf=$id"]];
      foreach (STEP_IDS as $i => $sid) $fun[] = [($i + 1) . '. ' . STEP_TITLES[$sid], $s['steps'][$i + 1], $pct($s['steps'][$i + 1], $s['signups']) . '% of sign-ups', 'applicants.php?inf=' . $id . '&min_steps=' . ($i + 1)];
      $fun[] = ['Offer made', $s['offers'], $pct($s['offers'], $s['signups']) . '% of sign-ups', null];
      echo chart_bars($fun, max(1, $s['visitors'], $s['signups']));
    ?>
  </div>
  <div class="cp-card"><div class="cp-cardhead"><h2>Where their students are now</h2></div><p class="cp-muted cp-cardsub">The step each student is currently on</p>
    <?php
      $now = [];
      foreach (STEP_IDS as $i => $sid) $now[] = ['On step ' . ($i + 1) . ': ' . STEP_TITLES[$sid], $atStep[$sid], '', 'applicants.php?inf=' . $id . '&stage=' . $sid];
      $now[] = ['Completed (result out / registered)', $atStep['done'], '', 'applicants.php?inf=' . $id . '&stage=done'];
      if ($atStep['disqualified']) $now[] = ['Disqualified in CBCAT', $atStep['disqualified'], '', 'applicants.php?inf=' . $id . '&stage=disqualified'];
      echo chart_bars($now, max(1, $s['signups']), 'No students yet.');
    ?>
  </div>
</section>

<section class="cp-card cp-table-wrap">
  <div class="cp-cardhead" style="padding:18px 20px 6px"><h2>Students referred by <?= h($inf['name']) ?> (<?= count($students) ?>)</h2><?php if ($students): ?><a href="?id=<?= $id ?>&amp;export=csv">Export CSV</a><?php endif; ?></div>
  <table class="cp-table cp-table--list">
    <thead><tr><th>Student</th><th>Programme · city</th><th>7-step progress <small>(hover a dot for the date)</small></th><th>Fee</th><th>CBCAT</th><th>Interview · result</th><th>Signed up</th></tr></thead>
    <tbody>
    <?php if (!$students): ?><tr><td colspan="7" class="cp-empty">No students have signed up through this link yet.</td></tr><?php endif; ?>
    <?php foreach ($students as $r): $d = app_data($r); $c = $d['cbcat'] ?? []; $res = $d['result']['decision'] ?? ''; ?>
      <tr data-href="applicant.php?id=<?= (int) $r['id'] ?>">
        <td><div class="cp-who"><span class="cp-avatar"><?= h(initials($r['name'])) ?></span><span><a href="applicant.php?id=<?= (int) $r['id'] ?>"><b><?= h($r['name']) ?></b></a><small><?= h($r['phone']) ?></small><small><?= h($r['email']) ?></small></span></div></td>
        <td><b class="cp-prog"><?= h(program_short($r['program'])) ?></b><small><?= h($d['details']['city'] ?? '—') ?></small></td>
        <td><span class="cp-stage cp-stage--<?= h($r['stage']) ?>"><?= h(stage_label($r['stage'])) ?></span><?= step_dots($r) ?><small class="cp-laststep"><?= (int) $r['steps_done'] ?>/7 · last step <?= h(ago(last_step_at($r))) ?></small></td>
        <td><?= !empty($d['fee']['paid']) ? '<span class="cp-yes">✓ Paid</span>' : '<span class="cp-dash">—</span>' ?></td>
        <td><?= match ($c['status'] ?? '') { 'completed' => '<b>' . (int) ($c['score'] ?? 0) . '</b>/' . (int) ($c['total'] ?? 100), 'exempt' => '<span class="cp-yes">Exempt</span>', 'disqualified' => '<span class="cp-no">Disqualified</span>', 'in_test' => '<span class="cp-pend">In progress</span>', default => '<span class="cp-dash">—</span>' } ?></td>
        <td><?= match ($d['interview']['status'] ?? '') { 'completed' => '<span class="cp-yes">✓ Interviewed</span>', 'scheduled' => h(date('d M, g:i A', strtotime($d['interview']['slot']))), default => '' } ?><br><?= match ($res) { 'accepted' => '<span class="cp-yes">Accepted</span>', 'waitlist' => '<span class="cp-pend">Waitlist</span>', 'rejected' => '<span class="cp-no">Not selected</span>', default => ($d['interview'] ?? null) ? '' : '<span class="cp-dash">—</span>' } ?></td>
        <td><span data-tip="<?= h(dt($r['created_at'])) ?>"><?= h(ago($r['created_at'])) ?></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php page_end();
