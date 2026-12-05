<?php
/* Admin settings: how online interviews, interview emails and reminders work. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if (($_POST['do'] ?? '') === 'round') {
        $r = (int) ($_POST['round'] ?? 0);
        if ($r < 1 || $r > 6) flash('Choose a round between 1 and 6.', 'err');
        else {
            $old = current_admission_round();
            setting_set('admission_round', (string) $r);
            log_activity(null, 'admission_round_changed', "Round $old → Round $r", (int) $me['id']);
            flash("Admission round set to Round $r. Admissions confirmed from now on are paid to consultants at the " . admission_round_label($r) . ' rate.');
        }
    }
    redirect('settings.php');
}

$alerts = cfg('mail.interview_alerts') ?: [];
$mailOn = mail_configured();
$preview = !empty(cfg('mail.preview'));
$mins = interview_minutes();
$morning = (string) (cfg('interview.reminder_morning') ?? '08:00');
$before = (int) (cfg('interview.reminder_before_minutes') ?? 15);
$lastRun = setting_get('reminders_last_run');
$lastTs = $lastRun !== '' ? strtotime($lastRun) : 0;
$cronOk = $lastTs && time() - $lastTs < 10 * 60;

// interviews coming up that still have no Google Meet link
$missing = [];
foreach (db()->query("SELECT * FROM applicants WHERE JSON_UNQUOTE(JSON_EXTRACT(interview, '$.status')) = 'scheduled' AND (JSON_EXTRACT(interview, '$.link') IS NULL OR JSON_UNQUOTE(JSON_EXTRACT(interview, '$.link')) = '')")->fetchAll() as $r) {
    $ts = strtotime((string) (app_data($r)['interview']['slot'] ?? ''));
    if ($ts && $ts > time() - 3600) $missing[] = ['row' => $r, 'ts' => $ts];
}
usort($missing, fn($a, $b) => $a['ts'] <=> $b['ts']);

page_start('Settings', $me);
?>
<div class="ad-pagehead">
  <div><h1>Settings</h1><p class="ad-muted">How online interviews, interview emails and reminders work.</p></div>
</div>

<?php if ($missing): ?>
<div class="ad-nextaction" style="margin-bottom:16px">
  <b>Action needed:</b> <?= count($missing) ?> upcoming interview<?= count($missing) > 1 ? 's have' : ' has' ?> no Google Meet link yet —
  <?= implode(', ', array_map(fn($m) => '<a href="applicant.php?id=' . (int) $m['row']['id'] . '#sec-interview">' . h($m['row']['name']) . ' (' . h(date('D d M, g:i A', $m['ts'])) . ')</a>', $missing)) ?>
</div>
<?php endif; ?>

<section class="ad-card" style="margin-bottom:16px">
  <h2>Admission round</h2>
  <p class="ad-muted">The round admissions are in right now. Each student who confirms admission (pays the registration fee) is recorded with this round, which sets their consultant's payout (MoU Annexure 1). Change it when a new round starts.</p>
  <form method="post" class="ad-inline"><?= csrf_field() ?><input type="hidden" name="do" value="round">
    <label>Current round<select name="round"><?php for ($r = 1; $r <= 6; $r++): ?><option value="<?= $r ?>" <?= $r === current_admission_round() ? 'selected' : '' ?>>Round <?= $r ?> (<?= h(admission_round_label($r)) ?> rate)</option><?php endfor; ?></select></label>
    <button class="ad-btn ad-btn--primary">Save round</button>
  </form>
  <table class="ad-table" style="margin-top:14px"><thead><tr><th>Programme</th><th class="ad-num">Per application</th><th class="ad-num">Rounds 1 &amp; 2</th><th class="ad-num">Rounds 3 &amp; 4</th><th class="ad-num">Rounds 5 &amp; 6</th></tr></thead><tbody>
    <?php foreach (cfg('consultant.admission') as $pk => $rr): ?><tr><td><?= h(cfg('programs')[$pk]['label'] ?? $pk) ?></td><td class="ad-num"><?= inr(cfg('consultant.per_application')) ?></td><td class="ad-num"><?= inr($rr[1]) ?></td><td class="ad-num"><?= inr($rr[3]) ?></td><td class="ad-num"><?= inr($rr[5]) ?></td></tr><?php endforeach; ?>
  </tbody></table>
  <p class="ad-muted" style="font-size:.8rem;margin-top:8px">Payout figures and the <?= h(cfg('consultant.trip.name')) ?> targets (<?= (int) cfg('consultant.trip.applications') ?> applications + <?= (int) cfg('consultant.trip.admissions') ?> admissions): config/config.php → consultant.</p>
</section>

<div class="ad-row ad-row--2-1">
  <section class="ad-card">
    <h2>Online interviews (Google Meet)</h2>
    <p class="ad-muted">Each interview is <?= $mins ?> minutes, on Google Meet. The admissions team creates the meeting link.</p>
    <h3 class="ad-subhead">How it works</h3>
    <ol class="ad-list">
      <li><b>Student books a slot.</b> The student gets a confirmation email. The admissions team gets an email asking them to <i>create a Google Meet link and add it in the admin panel</i>.</li>
      <li><b>Create the link</b> in Google Meet or Google Calendar (an event of <?= $mins ?> minutes at the booked time).</li>
      <li><b>Add it:</b> open the student's page → <i>6. Interview</i> → paste it in <i>Google Meet link</i> → Save. The student and the team are emailed the link, and it shows on the student's application page.</li>
      <li><b>Reminders</b> go out automatically (see right). If the link is still missing, the team's reminder says so.</li>
    </ol>
    <p class="ad-muted" style="margin-top:10px">Need to change the time? Pick a new time on the student's page and Save — the student is emailed the new time and the reminders are sent again for it.</p>
  </section>

  <section class="ad-card">
    <h2>Interview emails</h2>
    <dl class="ad-kv" style="grid-template-columns:1fr">
      <div><dt>Email sending</dt><dd><?= $mailOn ? ($preview ? '<span class="ad-pend">Preview mode — saved to storage/logs, not sent</span>' : '<span class="ad-yes">On</span> · from ' . h((string) cfg('mail.from'))) : '<span class="ad-no">Not set up</span>' ?></dd></div>
      <div><dt>Admissions team</dt><dd><?= $alerts ? implode('<br>', array_map('h', $alerts)) : '—' ?></dd></div>
      <div><dt>Student</dt><dd>At the email address in their Student details.</dd></div>
      <div><dt>Reminders (student + team)</dt><dd>At <?= h(date('g:i A', strtotime($morning))) ?> on the interview day, and <?= $before ?> minutes before it starts.</dd></div>
      <div><dt>Reminder schedule</dt><dd><?= $cronOk ? '<span class="ad-yes">Running</span> · last checked ' . h(date('g:i A', $lastTs)) : ($lastTs ? '<span class="ad-no">Stopped</span> · last ran ' . h(date('d M, g:i A', $lastTs)) : '<span class="ad-no">Not set up yet</span>') ?></dd></div>
    </dl>
    <h3 class="ad-subhead" style="margin-top:18px">Application fee</h3>
    <dl class="ad-kv" style="grid-template-columns:1fr">
      <div><dt>Payment</dt><dd><?php
        $pm = (string) cfg('payment_mode');
        $rz = cfg('razorpay') ?: [];
        if ($pm === 'razorpay' && !empty($rz['key_id']) && !empty($rz['key_secret'])) {
            echo str_starts_with((string) $rz['key_id'], 'rzp_test_') ? '<span class="ad-pend">Razorpay TEST mode — no real money</span>' : '<span class="ad-yes">Razorpay live</span>';
            echo empty($rz['webhook_secret']) ? ' · <span class="ad-no">webhook secret missing</span>' : '';
        } elseif ($pm === 'razorpay') echo '<span class="ad-no">Razorpay chosen but keys missing</span> — students see the manual instructions';
        elseif ($pm === 'demo') echo '<span class="ad-pend">Demo — Pay button takes no money</span>';
        else echo 'Manual — the team collects payment and marks it paid';
      ?></dd></div>
      <div><dt>Fee</dt><dd>₹<?= number_format((float) cfg('app_fee')) ?></dd></div>
      <div><dt>Registration fee</dt><dd>₹<?= number_format((float) cfg('reg_fee')) ?> <small class="ad-muted">(after an offer · config/env.php → reg_fee)</small></dd></div>
    </dl>
    <p class="ad-muted" style="margin-top:12px;font-size:.8rem">Payment: config/env.php → payment_mode and razorpay. Recipients: config/env.php → mail → interview_alerts. Reminder times: config/config.php → interview. Reminders need <code>php cron/reminders.php</code> to run every minute (see SETUP.md).</p>
  </section>
</div>
<?php page_end();
