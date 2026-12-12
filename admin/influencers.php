<?php
/* All consultants: performance table + add a new consultant (gets one permanent referral code). */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'add') {
    csrf_check();
    $name = clean_str($_POST['name'] ?? '', 100);
    $email = strtolower(clean_str($_POST['email'] ?? '', 150));
    $phone = preg_replace('/\D/', '', (string) ($_POST['phone'] ?? '')) ?? '';
    $platform = clean_str($_POST['platform'] ?? '', 60);
    $handle = clean_str($_POST['handle'] ?? '', 120);
    $notes = clean_str($_POST['notes'] ?? '', 500);
    $code = cbc_ref_normalize($_POST['code'] ?? '');
    $_SESSION['inf_form'] = compact('name', 'email', 'phone', 'platform', 'handle', 'notes') + ['code' => (string) ($_POST['code'] ?? '')];

    if (mb_strlen($name) < 2) flash('Please enter the consultant\'s name.', 'err');
    elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) flash('Please enter a valid email — the consultant logs in with it.', 'err');
    elseif ($phone !== '' && !preg_match('/^[6-9]\d{9}$/', $phone)) flash('Phone must be a 10-digit Indian mobile number (or leave it empty).', 'err');
    elseif ($code === null) flash('Referral code: 3–20 letters and numbers only (no spaces).', 'err');
    elseif (influencer_by_code($code, false)) flash("The code $code is already used by another consultant. Codes are unique — choose another.", 'err');
    else {
        $password = 'CBC-' . strtoupper(bin2hex(random_bytes(3))) . random_int(10, 99); // given to the consultant once
        try {
            db()->prepare('INSERT INTO influencers (code, name, email, phone, platform, handle, notes, password_hash, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$code, $name, $email, $phone, $platform, $handle, $notes, password_hash($password, PASSWORD_DEFAULT), $me['id']]);
            $id = (int) db()->lastInsertId();
            unset($_SESSION['inf_form']);
            log_activity(null, 'influencer_added', "$name ($code)", (int) $me['id']);
            $_SESSION['inf_new_password'] = [$id, $password];
            redirect('influencer.php?id=' . $id);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') throw $e;
            flash('That email or code is already used by another consultant.', 'err');
        }
    }
    redirect('influencers.php#add');
}

$form = $_SESSION['inf_form'] ?? [];
unset($_SESSION['inf_form']);

$rows = db()->query("SELECT i.*,
    (SELECT COUNT(DISTINCT visitor) FROM referral_clicks c WHERE c.influencer_id = i.id) visitors,
    (SELECT COUNT(*) FROM applicants a WHERE a.influencer_id = i.id) signups,
    (SELECT COUNT(*) FROM applicants a WHERE a.influencer_id = i.id AND a.created_at >= NOW() - INTERVAL 7 DAY) signups_week,
    s.s1, s.s2, s.s3, s.s4, s.s5, s.s6, s.s7, s.s8, s.offers, s.last_activity
    FROM influencers i LEFT JOIN (SELECT influencer_id,
        SUM(steps_done >= 1) s1, SUM(steps_done >= 2) s2, SUM(steps_done >= 3) s3, SUM(steps_done >= 4) s4,
        SUM(steps_done >= 5) s5, SUM(steps_done >= 6) s6, SUM(steps_done >= 7) s7, SUM(steps_done >= 8) s8,
        SUM(JSON_UNQUOTE(JSON_EXTRACT(result, '$.decision')) = 'accepted') offers, MAX(updated_at) last_activity
        FROM applicants WHERE influencer_id IS NOT NULL GROUP BY influencer_id) s ON s.influencer_id = i.id
    ORDER BY i.active DESC, signups DESC, i.name")->fetchAll();
foreach ($rows as &$r) $r['visitors'] = influencer_visitors((int) $r['id']); // never fewer than sign-ups
unset($r);
$tot = influencer_stats(null);

/* ---------- consultant payouts (MoU Annexure 1) ---------- */
$earn = [];
$paidBy = consultant_paid_totals(); // money already transferred, recorded by hand
$pay = ['total' => 0, 'app' => 0, 'adm' => 0, 'upcoming' => 0, 'next_date' => null, 'next_amount' => 0, 'next_people' => 0];
$calendar = []; // release date => ['amount', 'lines' => [...]]
$today = date('Y-m-d');
foreach ($rows as $r) {
    $e = consultant_earnings((int) $r['id']);
    $earn[(int) $r['id']] = $e;
    $pay['total'] += $e['total']; $pay['app'] += $e['application_total']; $pay['adm'] += $e['admission_total']; $pay['upcoming'] += $e['upcoming'];
    $pay['next_date'] = $e['next_application_date'];
    if ($e['next_application_amount']) { $pay['next_amount'] += $e['next_application_amount']; $pay['next_people']++; }
    foreach ($e['lines'] as $l) {
        if ($l['release'] < $today) continue;
        $calendar[$l['release']] ??= ['amount' => 0, 'lines' => []];
        $calendar[$l['release']]['amount'] += $l['amount'];
        $calendar[$l['release']]['lines'][] = $l + ['consultant' => $r['name'], 'cid' => (int) $r['id']];
    }
}
ksort($calendar);
$pay['next_date'] ??= date('Y-m-') . str_pad((string) cfg('consultant.application_payday'), 2, '0', STR_PAD_LEFT);

// CSV of every payout line, for the accounts team
if (($_GET['export'] ?? '') === 'payouts') {
    log_activity(null, 'admin_export', 'Consultant payouts CSV', (int) $me['id']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="consultant-payouts-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Consultant', 'Code', 'Student', 'Programme', 'For', 'Round', 'Amount (INR)', 'Earned on', 'Release date']);
    foreach ($rows as $r) foreach ($earn[(int) $r['id']]['lines'] as $l) {
        fputcsv($out, [$r['name'], $r['code'], $l['student'], program_short($l['program']), $l['type'] === 'admission' ? 'Full admission' : 'Application',
            $l['type'] === 'admission' ? 'Round ' . $l['round'] : '', $l['amount'], date('Y-m-d', strtotime($l['at'])), $l['release']]);
    }
    exit;
}

$direct = (int) db()->query('SELECT COUNT(*) FROM applicants WHERE influencer_id IS NULL')->fetchColumn();
$pct = fn($a, $b) => $b ? round($a / $b * 100) : 0;

page_start('Consultants', $me);
?>
<div class="cp-pagehead">
  <div><h1>Consultants</h1><p class="cp-muted">Each consultant has one permanent referral code. Students who open their link are credited to them automatically — nobody types a code.</p></div>
  <div class="cp-pagehead-actions"><a class="cp-btn cp-btn--primary" href="#add">+ Add consultant</a></div>
</div>

<section class="cp-kpis">
  <div class="cp-kpi cp-kpi--hero"><small>Students from consultants</small><b><?= $tot['signups'] ?></b><span><?= $tot['signups_week'] ?> this week · <?= $direct ?> came directly</span></div>
  <div class="cp-kpi"><small>Active consultants</small><b><?= count(array_filter($rows, fn($r) => $r['active'])) ?></b><span><?= count($rows) ?> in total</span></div>
  <div class="cp-kpi"><small>People who opened a link</small><b><?= $tot['visitors'] ?></b><span><?= $pct($tot['signups'], $tot['visitors']) ?>% signed up</span></div>
  <div class="cp-kpi"><small>Paid the fee</small><b><?= $tot['paid'] ?></b><span><?= $pct($tot['paid'], $tot['signups']) ?>% of referred sign-ups</span></div>
  <div class="cp-kpi"><small>Offers made</small><b><?= $tot['offers'] ?></b><span>to referred students</span></div>
</section>

<div class="cp-pagehead" style="margin-top:6px">
  <div><h2 style="font-size:1.25rem;margin:0">Consultant payouts</h2><p class="cp-muted"><?= inr(cfg('consultant.per_application')) ?> per application (released on the <?= (int) cfg('consultant.application_payday') ?>th of the next month) · full-admission payout by programme and round (released within <?= (int) cfg('consultant.admission_days') ?> days) · current round: <b><?= h(admission_round_label(current_admission_round())) ?></b> (<a href="settings.php">change</a>)</p></div>
  <div class="cp-pagehead-actions"><a class="cp-btn" href="influencers.php?export=payouts">Download payouts (CSV)</a></div>
</div>
<section class="cp-kpis">
  <div class="cp-kpi cp-kpi--hero"><small>Total earned by consultants</small><b><?= inr($pay['total']) ?></b><span><?= inr($pay['upcoming']) ?> still to be released · <?= inr(array_sum($paidBy)) ?> paid so far</span></div>
  <div class="cp-kpi"><small>Application payouts</small><b><?= inr($pay['app']) ?></b><span><?= array_sum(array_map(fn($e) => $e['applications'], $earn)) ?> applications</span></div>
  <div class="cp-kpi"><small>Admission payouts</small><b><?= inr($pay['adm']) ?></b><span><?= array_sum(array_map(fn($e) => $e['admissions'], $earn)) ?> confirmed admissions</span></div>
  <div class="cp-kpi"><small>Next payout · <?= h(date('d M Y', strtotime($pay['next_date']))) ?></small><b><?= inr($pay['next_amount']) ?></b><span>application payouts to <?= (int) $pay['next_people'] ?> consultant<?= $pay['next_people'] === 1 ? '' : 's' ?></span></div>
</section>

<section class="cp-row cp-row--2-1">
  <div class="cp-card cp-table-wrap" style="padding:0">
    <div class="cp-cardhead" style="padding:18px 20px 0"><h2>Earnings by consultant</h2></div>
    <table class="cp-table">
      <thead><tr><th>Consultant</th><th class="cp-num">Applications</th><th class="cp-num">Admissions</th><th class="cp-num">Total earned</th><th class="cp-num">Paid</th><th class="cp-num">Balance due</th><th class="cp-num">Still to release</th><th>Trip <small class="cp-muted">apps · adm.</small></th></tr></thead>
      <tbody>
      <?php if (!$rows): ?><tr><td colspan="8" class="cp-empty">No consultants yet.</td></tr><?php endif; ?>
      <?php foreach ($rows as $r): $e = $earn[(int) $r['id']]; $t = $e['trip']; $pd = $paidBy[(int) $r['id']] ?? 0; $due = max(0, $e['total'] - $e['upcoming'] - $pd); ?>
        <tr data-href="influencer.php?id=<?= (int) $r['id'] ?>">
          <td><a href="influencer.php?id=<?= (int) $r['id'] ?>"><b><?= h($r['name']) ?></b></a> <small class="cp-muted"><?= h($r['code']) ?></small></td>
          <td class="cp-num"><?= inr($e['application_total']) ?><small class="cp-muted"><?= (int) $e['applications'] ?> × <?= inr(cfg('consultant.per_application')) ?></small></td>
          <td class="cp-num"><?= inr($e['admission_total']) ?><small class="cp-muted"><?= (int) $e['admissions'] ?> confirmed</small></td>
          <td class="cp-num"><b><?= inr($e['total']) ?></b></td>
          <td class="cp-num"><?= $pd ? inr($pd) : '<span class="cp-dash">—</span>' ?></td>
          <td class="cp-num"><?= $due ? '<b>' . inr($due) . '</b>' : '<span class="cp-dash">—</span>' ?></td>
          <td class="cp-num"><?= $e['upcoming'] ? inr($e['upcoming']) : '<span class="cp-dash">—</span>' ?></td>
          <td><?php if ($t['won']): ?><span class="cp-pill cp-pill--ok">🎉 Won</span><?php else: ?><small class="cp-muted" title="applications / admissions"><?= (int) $e['applications'] ?>/<?= (int) $t['applications'] ?> · <?= (int) $e['admissions'] ?>/<?= (int) $t['admissions'] ?></small><div class="cp-bar"><span style="width:<?= min($t['app_pct'], $t['adm_pct']) ?>%"></span></div><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Upcoming releases</h2></div>
    <p class="cp-muted cp-cardsub">What must be paid to consultants, by date</p>
    <?php if (!$calendar): ?><p class="cp-muted">Nothing to release yet.</p><?php endif; ?>
    <ul class="cp-list">
    <?php foreach (array_slice($calendar, 0, 8, true) as $date => $c): ?>
      <li><b><?= h(date('d M Y', strtotime($date))) ?> — <?= inr($c['amount']) ?></b>
        <small><?php
          $by = [];
          foreach ($c['lines'] as $l) { $by[$l['consultant']] = ($by[$l['consultant']] ?? 0) + $l['amount']; }
          echo h(implode(' · ', array_map(fn($n, $a) => $n . ' ' . inr($a), array_keys($by), $by)));
        ?></small></li>
    <?php endforeach; ?>
    </ul>
  </div>
</section>

<h2 style="font-size:1.25rem;margin:22px 0 10px">Student progress by consultant</h2>
<div class="cp-card cp-table-wrap">
  <table class="cp-table">
    <thead>
      <tr><th rowspan="2">Consultant</th><th rowspan="2">Code</th><th rowspan="2" class="cp-num" data-tip="People who opened their link (each person counted once a day)">Visitors</th><th rowspan="2" class="cp-num">Sign-ups</th><th colspan="<?= STEP_COUNT ?>" class="cp-center cp-stephead">Students who completed each step <small>· click a number to see them</small></th><th rowspan="2" class="cp-num">Offers</th><th rowspan="2">Last activity</th></tr>
      <tr class="cp-stepcols"><?php foreach (STEP_IDS as $i => $sid): ?><th data-tip="Step <?= $i + 1 ?>: <?= h(STEP_TITLES[$sid]) ?>"><b><?= $i + 1 ?></b><small><?= h(['details' => 'Details', 'fee' => 'Fee', 'profiling' => 'Profile', 'video' => 'Video', 'cbcat' => 'CBCAT', 'interview' => 'Interview', 'result' => 'Result', 'registration' => 'Reg. fee'][$sid]) ?></small></th><?php endforeach; ?></tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="<?= STEP_COUNT + 6 ?>" class="cp-empty">No consultants yet. Add your first one below.</td></tr><?php endif; ?>
    <?php foreach ($rows as $r): ?>
      <tr data-href="influencer.php?id=<?= (int) $r['id'] ?>" class="<?= $r['active'] ? '' : 'cp-inactive' ?>">
        <td><div class="cp-who"><span class="cp-avatar"><?= h(initials($r['name'])) ?></span><span><a href="influencer.php?id=<?= (int) $r['id'] ?>"><b><?= h($r['name']) ?></b></a><small data-tip="<?= h($r['email']) ?>"><?= h(trim($r['platform'] . ' ' . $r['handle']) ?: 'Consultant') ?></small><?= $r['active'] ? '' : '<span class="cp-pill cp-pill--err">Paused</span>' ?></span></div></td>
        <td><b class="pt-code"><?= h($r['code']) ?></b></td>
        <td class="cp-num"><?= (int) $r['visitors'] ?></td>
        <td class="cp-num"><a href="applicants.php?inf=<?= (int) $r['id'] ?>"><b><?= (int) $r['signups'] ?></b></a><?= $r['signups_week'] ? '<small class="cp-yes">+' . (int) $r['signups_week'] . ' this week</small>' : '' ?></td>
        <?php for ($n = 1; $n <= STEP_COUNT; $n++): $v = (int) $r['s' . $n]; ?>
          <td class="cp-num cp-stepcell"><?= $v ? '<a href="applicants.php?inf=' . (int) $r['id'] . '&amp;min_steps=' . $n . '" data-tip="' . $v . ' of ' . (int) $r['signups'] . ' students completed step ' . $n . ' (' . h(STEP_TITLES[STEP_IDS[$n - 1]]) . ')">' . $v . '</a>' : '<span class="cp-dash">0</span>' ?></td>
        <?php endfor; ?>
        <td class="cp-num"><?= (int) $r['offers'] ?></td>
        <td><?= $r['last_activity'] ? '<span data-tip="' . h(dt($r['last_activity'])) . '">' . h(ago($r['last_activity'])) . '</span>' : '<span class="cp-dash">—</span>' ?></td>      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<section class="cp-card" id="add">
  <h2>Add a consultant</h2>
  <p class="cp-muted">The referral code can't be changed later, so every link they ever share stays the same. A login password is created automatically and shown once on the next page.</p>
  <form method="post" class="cp-formgrid">
    <?= csrf_field() ?><input type="hidden" name="do" value="add">
    <label>Full name *<input name="name" required value="<?= h($form['name'] ?? '') ?>" data-codesrc></label>
    <label>Email (their login) *<input type="email" name="email" required value="<?= h($form['email'] ?? '') ?>"></label>
    <label>Mobile<input name="phone" inputmode="numeric" maxlength="10" value="<?= h($form['phone'] ?? '') ?>"></label>
    <label>Platform<select name="platform"><?php foreach (['', 'Instagram', 'YouTube', 'Facebook', 'LinkedIn', 'X (Twitter)', 'Telegram', 'WhatsApp', 'School / counsellor', 'Other'] as $o): ?><option <?= ($form['platform'] ?? '') === $o ? 'selected' : '' ?>><?= h($o) ?></option><?php endforeach; ?></select></label>
    <label>Handle / channel<input name="handle" placeholder="@username" value="<?= h($form['handle'] ?? '') ?>"></label>
    <label>Referral code *<input name="code" required pattern="[A-Za-z0-9]{3,20}" maxlength="20" style="text-transform:uppercase" placeholder="e.g. PRIYA25" value="<?= h($form['code'] ?? '') ?>" data-codeout><small>3–20 letters/numbers. Suggested from the name; you can change it now, not later.</small></label>
    <label class="cp-span">Notes (internal)<input name="notes" placeholder="Deal, commission, campaign…" value="<?= h($form['notes'] ?? '') ?>"></label>
    <div class="cp-span"><button class="cp-btn cp-btn--primary">Create consultant</button></div>
  </form>
</section>
<script>
// suggest a code from the first name while typing (only if the admin hasn't typed their own)
(() => {
  const src = document.querySelector('[data-codesrc]'), out = document.querySelector('[data-codeout]');
  let touched = !!out.value;
  out.addEventListener('input', () => { touched = true; out.value = out.value.toUpperCase().replace(/[^A-Z0-9]/g, ''); });
  src.addEventListener('input', () => {
    if (touched) return;
    const first = (src.value.trim().split(/\s+/)[0] || '').toUpperCase().replace(/[^A-Z]/g, '').slice(0, 8);
    out.value = first ? first + String(Math.floor(10 + Math.random() * 90)) : '';
  });
})();
</script>
<?php page_end();
