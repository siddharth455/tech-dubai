<?php
/* Consultant dashboard: their one referral link, its results, and the students who joined through it. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_partner();

// the discount the consultant's referral code gives on the application fee (one option at a time, or none)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'discount') {
    csrf_check();
    $disc = (int) ($_POST['discount'] ?? 0);
    if ($disc !== 0 && !in_array($disc, REFERRAL_DISCOUNTS, true)) {
        flash('Please choose one of the discount options.', 'err');
    } else {
        db()->prepare('UPDATE influencers SET discount = ? WHERE id = ?')->execute([$disc, $me['id']]);
        log_activity(null, 'influencer_discount', $me['code'] . ' → ' . ($disc ? '₹' . $disc . ' off' : 'no discount'));
        flash($disc ? 'Saved — students using your code ' . $me['code'] . ' now get ' . inr($disc) . ' off the application fee.' : 'Saved — your code no longer gives a discount.');
    }
    redirect('index.php#discount');
}
$myDisc = in_array((int) $me['discount'], REFERRAL_DISCOUNTS, true) ? (int) $me['discount'] : 0;
$appFee = fee_amount('fee');

$links = referral_links($me['code']);
$s = influencer_stats((int) $me['id']);
$pct = fn($a, $b) => $b ? round($a / $b * 100) : 0;

$st = db()->prepare('SELECT id, name, program, stage, steps_done, created_at, details, fee, result, registration FROM applicants WHERE influencer_id = ? ORDER BY created_at DESC LIMIT 500');
$st->execute([$me['id']]);
$students = $st->fetchAll();

$e = consultant_earnings((int) $me['id']);
$cc = cfg('consultant');
$curRound = current_admission_round();
$inr = 'inr';
$curPair = $curRound % 2 ? $curRound : $curRound - 1; // 1, 3 or 5

$today = date('Y-m-d');
$released = $e['total'] - $e['upcoming']; // release date has passed
$payments = consultant_payments((int) $me['id']); // money Career Buddy has actually sent to their bank (recorded by an admin)
$received = array_sum(array_map(fn($p) => (int) $p['amount'], $payments));
$maxAdm = max(array_map(fn($r) => max($r), $cc['admission'])); // best admission payout (Rounds 1 & 2)
$nextAdm = null; // the soonest admission payout still to come
foreach ($e['lines'] as $l) if ($l['type'] === 'admission' && $l['release'] >= $today && (!$nextAdm || $l['release'] < $nextAdm['release'])) $nextAdm = $l;

/** plain-language status + what happens next, for one student */
$studentStatus = function (array $r) use ($cc, $inr): array {
    $reg = jdecode($r['registration']) ?? [];
    $fee = !empty(jdecode($r['fee'] ?? '')['paid']);
    $res = jdecode($r['result'])['decision'] ?? '';
    if (!empty($reg['paid'])) return ['ok', 'Admission confirmed', 'You earn the admission payout'];
    if ($res === 'accepted') return ['offer', 'Got an offer', 'Once they pay the registration fee, you earn the admission payout'];
    if ($res && $res !== 'accepted') return ['no', 'Not selected', 'You keep the ' . $inr($cc['per_application']) . ' for the application'];
    if ($fee) return ['go', 'Application paid', 'Now taking the test & interview'];
    return ['wait', 'Signed up', 'Waiting for them to pay the application fee — then you earn ' . $inr($cc['per_application'])];
};

$caption = "Want a global career in healthcare? Career Buddy College+ is now accepting applications for the 2027 cohort — B.Sc Nursing, GNM and Physiotherapy with international tracks."
    . ($myDisc ? " Use my referral code {$me['code']} to get " . inr($myDisc) . " off the application fee." : '')
    . " Apply here: " . $links['apply'];

partner_page_start('My dashboard', $me);
?>
<div class="cp-pagehead">
  <div><h1>Hi <?= h(explode(' ', $me['name'])[0]) ?> 👋</h1><p class="cp-muted">Here is what you've earned, how you earn more, and how your students are doing.</p></div>
</div>

<nav class="pt-jump" aria-label="On this page">
  <a href="#earnings">💰 My earnings</a><a href="#received">🏦 Money received</a><a href="#how">💡 How I earn</a><a href="#trip">✈️ Thailand trip</a><a href="#link">🔗 My link</a><a href="#discount">🏷️ Student discount</a><a href="#students">🎓 My students</a><a href="#history">🧾 Payment history</a><a href="#rates">📋 Rates &amp; rules</a>
</nav>

<!-- 1. EARNINGS -->
<section class="cp-card pt-earn" id="earnings">
  <div class="pt-earn-total">
    <small>Total you've earned so far</small>
    <b><?= $inr($e['total']) ?></b>
    <span><?= (int) $e['applications'] ?> application<?= $e['applications'] === 1 ? '' : 's' ?> × <?= $inr($cc['per_application']) ?> = <?= $inr($e['application_total']) ?>
      &nbsp;+&nbsp; <?= (int) $e['admissions'] ?> admission<?= $e['admissions'] === 1 ? '' : 's' ?> = <?= $inr($e['admission_total']) ?></span>
  </div>
  <div class="pt-earn-boxes">
    <div class="pt-ebox pt-ebox--next">
      <small>📅 Your next payment</small>
      <b><?= $inr($e['next_application_amount']) ?></b>
      <span>on <b><?= h(date('d M Y', strtotime($e['next_application_date']))) ?></b> — for applications<?= $e['next_application_amount'] ? '' : ' (none yet this cycle)' ?></span>
    </div>
    <div class="pt-ebox">
      <small>⏳ Admission payouts coming</small>
      <b><?= $inr(array_sum(array_map(fn($l) => $l['type'] === 'admission' && $l['release'] >= $today ? $l['amount'] : 0, $e['lines']))) ?></b>
      <span><?= $nextAdm ? 'next by <b>' . h(date('d M Y', strtotime($nextAdm['release']))) . '</b>' : 'paid within ' . (int) $cc['admission_days'] . ' days of a student\'s full payment' ?></span>
    </div>
    <div class="pt-ebox">
      <small>✅ Already released</small>
      <b><?= $inr($released) ?></b>
      <span>payment dates that have passed</span>
    </div>
    <div class="pt-ebox pt-ebox--maybe">
      <small>🎯 You could still earn</small>
      <b><?= $inr($e['potential']) ?></b>
      <span>if your students with an offer confirm admission</span>
    </div>
  </div>
  <div class="pt-received">
    <div class="pt-received-main"><small>🏦 Received in your bank account</small><b><?= $inr($received) ?></b>
      <span><?= $payments ? count($payments) . ' payment' . (count($payments) === 1 ? '' : 's') . ' · last on ' . h(dt($payments[0]['paid_on'], 'd M Y')) : 'No payments sent yet' ?></span></div>
    <div><small>Due to you, not yet received</small><b><?= $inr(max(0, $released - $received)) ?></b><span>released amounts still to be transferred</span></div>
    <a href="#received">See all payments →</a>
  </div>
</section>

<!-- 1b. MONEY RECEIVED -->
<section class="cp-card" id="received">
  <div class="cp-cardhead"><h2>🏦 Money received</h2><span class="cp-pill cp-pill--ok">Total <?= $inr($received) ?></span></div>
  <p class="cp-muted cp-cardsub">Every payment Career Buddy has sent to the bank account you gave us. If something here doesn't match your bank statement, please contact the admissions team.</p>
  <div class="cp-table-wrap">
  <table class="cp-table">
    <thead><tr><th>Date</th><th class="cp-num">Amount</th><th>Paid by</th><th>Reference / UTR</th><th>Note</th></tr></thead>
    <tbody>
    <?php if (!$payments): ?><tr><td colspan="5" class="cp-empty">No payments yet — they appear here as soon as we transfer money to you.</td></tr><?php endif; ?>
    <?php foreach ($payments as $p): ?>
      <tr>
        <td><?= h(dt($p['paid_on'], 'd M Y')) ?></td>
        <td class="cp-num"><b><?= $inr((int) $p['amount']) ?></b></td>
        <td><?= h($p['method'] ?: '—') ?></td>
        <td><?= h($p['reference'] ?: '—') ?></td>
        <td><small><?= h($p['note']) ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<!-- 2. HOW YOU EARN -->
<section class="cp-card" id="how">
  <div class="cp-cardhead"><h2>How you earn — in 3 simple steps</h2></div>
  <ol class="pt-steps">
    <li><span class="pt-step-n">1</span><div><b>Share your link or code</b><p>Send your link to students — anyone who signs up through it is counted as yours automatically. Students can also type your code <b><?= h($me['code']) ?></b> on the payment page<?= $myDisc ? ' to get <b>' . $inr($myDisc) . ' off</b> the application fee' : '' ?>.</p></div></li>
    <li><span class="pt-step-n">2</span><div><b>Student pays the application fee</b><p>You earn <b class="pt-money"><?= $inr($cc['per_application']) ?></b> per student. Paid on the <b><?= (int) $cc['application_payday'] ?>th of the next month</b>.</p></div></li>
    <li><span class="pt-step-n">3</span><div><b>Student confirms admission</b><p>You earn up to <b class="pt-money"><?= $inr($maxAdm) ?></b> per student (depends on course &amp; round — <a href="#rates">see rates</a>). Paid <b>within <?= (int) $cc['admission_days'] ?> days</b> of the student's full payment.</p></div></li>
  </ol>
  <p class="pt-tip">💡 Tip: students who confirm early (in <b><?= h(admission_round_label(1)) ?></b>) earn you the most. Right now it's <b><?= h(admission_round_label($curRound)) ?></b>.</p>
</section>

<!-- 3. TRIP -->
<?php $t = $e['trip']; ?>
<section class="cp-card pt-trip<?= $t['won'] ? ' is-won' : '' ?>" id="trip">
  <div class="pt-trip-head">
    <span class="pt-trip-icon" aria-hidden="true">✈️</span>
    <div>
      <h2><?= $t['won'] ? 'You\'ve earned the ' . h($t['name']) . '! 🎉' : 'Win a free ' . h($t['name']) ?></h2>
      <p class="cp-muted"><?= $t['won'] ? 'Congratulations — our team will contact you to plan your trip.' : 'Reach <b>both</b> targets below and we\'ll sponsor your trip to Thailand.' ?></p>
    </div>
  </div>
  <div class="pt-progress">
    <?php foreach ([['Applications', $e['applications'], $t['applications'], $t['app_pct'], 'students who paid the application fee'], ['Admissions', $e['admissions'], $t['admissions'], $t['adm_pct'], 'students who confirmed admission']] as [$label, $have, $goal, $p, $hint]): ?>
      <div class="pt-prog">
        <div class="pt-prog-top"><b><?= $label ?></b><span><b><?= (int) $have ?></b> of <?= (int) $goal ?></span></div>
        <div class="pt-prog-bar" role="progressbar" aria-label="<?= $label ?>" aria-valuemin="0" aria-valuemax="<?= (int) $goal ?>" aria-valuenow="<?= (int) $have ?>"><span style="width:<?= $p ?>%"></span></div>
        <small><?= $have >= $goal ? '✓ Target reached' : '<b>' . (int) ($goal - $have) . ' more</b> to go · ' . $hint ?></small>
      </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- 4. LINK -->
<section class="cp-card pt-linkcard" id="link">
  <div class="pt-codebox"><small>Your referral code</small><b class="pt-code"><?= h($me['code']) ?></b><span>Always the same — share your link as many times as you like.</span></div>
  <div class="pt-links">
    <?php foreach (['apply' => ['Apply page link', 'Best for "apply now" posts — opens the application form'], 'home' => ['Website link', 'Opens the Career Buddy College+ homepage']] as $k => [$label, $hint]): ?>
      <div class="pt-link">
        <label for="lnk-<?= $k ?>"><b><?= $label ?></b><small><?= $hint ?></small></label>
        <div class="pt-linkrow">
          <input id="lnk-<?= $k ?>" type="text" readonly value="<?= h($links[$k]) ?>" onclick="this.select()">
          <button type="button" class="cp-btn cp-btn--primary" data-copy="#lnk-<?= $k ?>">Copy</button>
        </div>
      </div>
    <?php endforeach; ?>
    <div class="pt-share">
      <a class="cp-btn" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode($caption) ?>">Share on WhatsApp</a>
      <button type="button" class="cp-btn" data-share="<?= h($links['apply']) ?>" data-text="<?= h($caption) ?>">Share…</button>
      <button type="button" class="cp-btn" data-copytext="<?= h($caption) ?>">Copy caption with link</button>
    </div>
  </div>
</section>

<!-- 4b. DISCOUNT -->
<section class="cp-card" id="discount">
  <div class="cp-cardhead"><h2>🏷️ Discount for your students</h2>
    <span class="cp-pill<?= $myDisc ? ' cp-pill--ok' : '' ?>"><?= $myDisc ? 'Now: ' . $inr($myDisc) . ' off' : 'No discount' ?></span></div>
  <p class="cp-muted cp-cardsub">Choose how much your referral code <b><?= h($me['code']) ?></b> takes off the <b><?= $inr($appFee) ?> application fee</b>. You can pick one option at a time and change it whenever you like — it applies to every student linked to you who has not paid yet. The discount is only for the application fee.</p>
  <form method="post" class="pt-disc"><?= csrf_field() ?><input type="hidden" name="do" value="discount">
    <div class="pt-disc-opts" role="radiogroup" aria-label="Discount">
      <?php foreach (array_merge(REFERRAL_DISCOUNTS, [0]) as $opt): ?>
        <label class="pt-disc-opt">
          <input type="radio" name="discount" value="<?= $opt ?>"<?= $opt === $myDisc ? ' checked' : '' ?>>
          <span><b><?= $opt ? $inr($opt) . ' off' : 'No discount' ?></b><small><?= $opt ? 'Student pays ' . $inr(max(1, $appFee - $opt)) : 'Student pays ' . $inr($appFee) ?></small></span>
        </label>
      <?php endforeach; ?>
    </div>
    <button class="cp-btn cp-btn--primary">Save discount</button>
  </form>
</section>

<!-- 5. STUDENTS -->
<section class="cp-card" id="students">
  <div class="cp-cardhead"><h2>My students</h2></div>
  <div class="pt-funnel">
    <?php foreach ([
        ['👀', $s['visitors'], 'opened your link'],
        ['📝', $s['signups'], 'signed up'],
        ['💳', $s['paid'], 'paid application fee'],
        ['🏅', $s['offers'], 'got an offer'],
        ['🎓', $e['admissions'], 'confirmed admission'],
    ] as $i => [$ic, $n, $label]): ?>
      <?php if ($i): ?><span class="pt-funnel-arrow" aria-hidden="true">→</span><?php endif; ?>
      <div class="pt-funnel-step"><span><?= $ic ?></span><b><?= (int) $n ?></b><small><?= $label ?></small></div>
    <?php endforeach; ?>
  </div>
  <p class="cp-muted" style="font-size:.82rem;margin:14px 0 8px">For the students' privacy, contact details are only visible to the admissions team.</p>
  <div class="cp-table-wrap">
  <table class="cp-table">
    <thead><tr><th>Student</th><th>Course</th><th>Status</th><th>What happens next</th><th class="cp-num">You earned</th></tr></thead>
    <tbody>
    <?php if (!$students): ?><tr><td colspan="5" class="cp-empty">No students yet — share your link to get started.</td></tr><?php endif; ?>
    <?php foreach ($students as $r): [$kind, $status, $next] = $studentStatus($r); $got = $e['by_student'][(int) $r['id']] ?? 0; ?>
      <tr>
        <td><div class="cp-who"><span class="cp-avatar"><?= h(initials($r['name'])) ?></span><div><b><?= h(partner_student_name($r['name'])) ?></b><small class="cp-muted">joined <?= h(dt($r['created_at'], 'd M Y')) ?></small></div></div></td>
        <td><?= h(program_short($r['program'])) ?></td>
        <td><span class="pt-status pt-status--<?= $kind ?>"><?= h($status) ?></span></td>
        <td><small><?= h($next) ?></small></td>
        <td class="cp-num"><?= $got ? '<b>' . $inr($got) . '</b>' : '<span class="cp-dash">—</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<!-- 6. HISTORY -->
<section class="cp-card" id="history">
  <div class="cp-cardhead"><h2>Payment history</h2></div>
  <p class="cp-muted cp-cardsub">Every amount you've earned and the date it is paid.</p>
  <div class="cp-table-wrap">
  <table class="cp-table">
    <thead><tr><th>Student</th><th>Earned for</th><th class="cp-num">Amount</th><th>Earned on</th><th>Payment</th></tr></thead>
    <tbody>
    <?php if (!$e['lines']): ?><tr><td colspan="5" class="cp-empty">Nothing yet — you earn <?= $inr($cc['per_application']) ?> as soon as a student from your link pays the application fee.</td></tr><?php endif; ?>
    <?php foreach ($e['lines'] as $l): $done = $l['release'] < $today; ?>
      <tr>
        <td><b><?= h(partner_student_name($l['student'])) ?></b> <small class="cp-muted"><?= h(program_short($l['program'])) ?></small></td>
        <td><?= $l['type'] === 'admission' ? '🎓 Admission <small class="cp-muted">' . h(admission_round_label($l['round'])) . '</small>' : '💳 Application' ?></td>
        <td class="cp-num"><b><?= $inr($l['amount']) ?></b></td>
        <td><?= h(dt($l['at'], 'd M Y')) ?></td>
        <td><?= $done ? '<span class="pt-status pt-status--ok">Released ' . h(dt($l['release'], 'd M')) . '</span>' : '<span class="pt-status pt-status--wait">' . ($l['type'] === 'admission' ? 'By ' : 'On ') . h(dt($l['release'], 'd M Y')) . '</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</section>

<!-- 7. RATES -->
<section class="cp-row cp-row--2-1" id="rates">
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Admission payout rates</h2><span class="cp-pill cp-pill--ok">Now: <?= h(admission_round_label($curRound)) ?></span></div>
    <p class="cp-muted cp-cardsub">What you earn when a student confirms admission. The highlighted column applies right now. Plus <?= $inr($cc['per_application']) ?> for every application.</p>
    <div class="cp-table-wrap"><table class="cp-table pt-payout">
      <thead><tr><th>Course</th><?php foreach ([1, 3, 5] as $rr): ?><th class="cp-num<?= $rr === $curPair ? ' is-cur' : '' ?>">Rounds <?= $rr ?> &amp; <?= $rr + 1 ?></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php foreach ($cc['admission'] as $pk => $rounds): ?>
        <tr><td><b><?= h(['bsc' => 'B.Sc. Nursing', 'gnm' => 'GNM', 'bpt' => 'BPT'][$pk] ?? $pk) ?></b><small class="cp-muted">Global Track · fee approx. <?= $inr($cc['indicative_fee'][$pk] ?? 0) ?></small></td>
          <?php foreach ([1, 3, 5] as $rr): ?><td class="cp-num<?= $rr === $curPair ? ' is-cur' : '' ?>"><?= $inr($rounds[$rr] ?? 0) ?></td><?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
  <div class="cp-card pt-notes">
    <div class="cp-cardhead"><h2>Payment rules</h2></div>
    <ul class="cp-list">
      <li><b>Application payouts</b> (<?= $inr($cc['per_application']) ?> each) are released on the <b><?= (int) $cc['application_payday'] ?>th of every month</b> for applications completed in the previous month.</li>
      <li><b>Full admission payouts</b> are released <b>within <?= (int) $cc['admission_days'] ?> days</b> of the full payment made by the student.</li>
      <li>An <b>application</b> counts once the student pays the application fee. An <b>admission</b> counts once the student pays the registration fee and confirms their seat.</li>
      <li>No amount is payable upfront. All amounts are in Indian Rupees (INR) per eligible student, as per your MoU (Annexure 1).</li>
    </ul>
  </div>
</section>
<?php partner_page_end();
