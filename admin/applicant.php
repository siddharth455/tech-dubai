<?php
/* One applicant: everything they submitted + admin actions. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$row = applicant_by_id($id);
if (!$row) { http_response_code(404); page_start('Not found', $me); echo '<section class="cp-card cp-emptystate"><h2>Applicant not found</h2><p class="cp-muted">There is no application with this number.</p><a class="cp-btn cp-btn--primary" href="applicants.php">Back to applicants</a></section>'; page_end(); exit; }
$row = cbcat_finalize_if_expired($row);

/* ---------------- actions ---------------- */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $do = (string) ($_POST['do'] ?? '');
    $d = app_data($row);
    $aid = (int) $me['id'];
    $back = 'applicant.php?id=' . $id;

    switch ($do) {
        case 'fee_paid':
            $amount = max(0, (int) ($_POST['amount'] ?? fee_due($row, 'fee')));
            $ref = clean_str($_POST['ref'] ?? '', 80);
            $method = clean_str($_POST['method'] ?? '', 40) ?: 'Offline';
            if (!step_unlocked('fee', $d) || !empty($d['fee']['paid'])) { flash('The fee can only be marked paid after Student Details are submitted.', 'err'); break; }
            save_step($id, 'fee', ['paid' => true, 'amount' => $amount, 'txn' => $ref ?: 'ADMIN-' . date('YmdHis'), 'method' => $method, 'at' => date('c'), 'by' => $me['name']]);
            log_activity($id, 'fee_marked_paid', "$method ₹$amount " . $ref, $aid);
            flash('Fee marked as paid.');
            break;

        case 'fee_undo':
            save_step($id, 'fee', null);
            log_activity($id, 'fee_unmarked', '', $aid);
            flash('Fee payment removed.');
            break;

        case 'registration_paid':
            $amount = max(0, (int) ($_POST['amount'] ?? fee_amount('registration')));
            $ref = clean_str($_POST['ref'] ?? '', 80);
            $method = clean_str($_POST['method'] ?? '', 40) ?: 'Offline';
            if (!offer_accepted($d) || !empty($d['registration']['paid'])) { flash('The registration fee can only be marked paid for an accepted applicant who has not paid yet.', 'err'); break; }
            save_step($id, 'registration', ['paid' => true, 'amount' => $amount, 'txn' => $ref ?: 'ADMIN-' . date('YmdHis'), 'method' => $method, 'at' => date('c'), 'by' => $me['name']]);
            log_activity($id, 'registration_marked_paid', "$method ₹$amount " . $ref, $aid);
            flash('Registration fee marked as paid.');
            break;

        case 'registration_undo':
            save_step($id, 'registration', null);
            log_activity($id, 'registration_unmarked', '', $aid);
            flash('Registration fee payment removed.');
            break;

        case 'interview_schedule':
            $slot = strtotime((string) ($_POST['slot'] ?? ''));
            $link = trim((string) ($_POST['link'] ?? ''));
            if (!$slot) { flash('Please pick a date and time.', 'err'); break; }
            if ($link !== '' && (!preg_match('#^https?://#i', $link) || !filter_var($link, FILTER_VALIDATE_URL))) { flash('The meeting link must be a full web address (https://…).', 'err'); break; }
            if (!step_unlocked('interview', $d)) { flash('The applicant has not reached the interview step yet.', 'err'); break; }
            if (!interview_lock_slot($id, $slot, 'admin')) {
                $st = db()->prepare('SELECT a.id, a.name FROM interview_slots s JOIN applicants a ON a.id = s.applicant_id WHERE s.slot_at = ?');
                $st->execute([date('Y-m-d H:i:s', $slot)]);
                $other = $st->fetch();
                flash('That time is already booked' . ($other ? ' by ' . $other['name'] . ' (#' . $other['id'] . ')' : '') . '. Please choose another time.', 'err');
                break;
            }
            // the Google Meet link the team created; left empty, a link added earlier is kept
            $prev = $d['interview'] ?? [];
            $link = $link !== '' ? $link : (string) ($prev['link'] ?? '');
            $wasBooked = ($prev['status'] ?? '') === 'scheduled' && !empty($prev['slot']);
            $sameTime = $wasBooked && intdiv((int) strtotime($prev['slot']), 60) === intdiv($slot, 60); // the form has minute precision
            $newLink = $link !== '' && $link !== ($prev['link'] ?? '');
            if ($sameTime && !$newLink) { flash('Nothing changed — the interview time and meeting link are the same.'); break; }
            $mode = !$wasBooked ? 'booked' : ($sameTime ? 'link' : 'updated'); // what the emails say
            $iv = ['status' => 'scheduled', 'slot' => date('c', $slot), 'by' => $me['name'], 'booked_at' => $sameTime ? ($prev['booked_at'] ?? date('c')) : date('c')];
            if ($link !== '') $iv['link'] = $link;
            if ($sameTime) foreach (['reminded_morning', 'reminded_soon'] as $k) if (!empty($prev[$k])) $iv[$k] = $prev[$k]; // don't repeat reminders already sent
            $row = save_step($id, 'interview', $iv);
            log_activity($id, 'interview_scheduled', date('D d M, g:i A', $slot) . ($link !== '' ? ' · Google Meet link ' . ($newLink ? 'added' : 'kept') : ' · no meeting link yet'), $aid);
            notify_student_interview($row, $slot, $mode);
            notify_interview_booked($row, $slot, $mode !== 'booked', $me['name'], $mode === 'link');
            flash(match ($mode) {
                'link' => 'Meeting link saved. The student and the admissions team have been emailed the link; the student also sees it on their page.',
                'updated' => 'Interview time updated. The student and the admissions team have been emailed.',
                default => 'Interview scheduled. The student and the admissions team have been emailed.',
            } . ($link === '' ? ' Remember to add the Google Meet link.' : ''));
            break;

        case 'interview_done':
            if (($d['interview']['status'] ?? '') !== 'scheduled') { flash('Schedule the interview first.', 'err'); break; }
            save_step($id, 'interview', array_merge($d['interview'], ['status' => 'completed', 'at' => date('c'), 'notes' => clean_str($_POST['notes'] ?? '', 2000), 'rating' => clean_str($_POST['rating'] ?? '', 2), 'by' => $me['name']]));
            log_activity($id, 'interview_completed', clean_str($_POST['notes'] ?? '', 200), $aid);
            flash('Interview marked as completed.');
            break;

        case 'result':
            $dec = (string) ($_POST['decision'] ?? '');
            if (!in_array($dec, ['accepted', 'waitlist', 'rejected'], true)) { flash('Choose a decision.', 'err'); break; }
            if (!step_unlocked('result', $d)) { flash('The interview must be completed before publishing a result.', 'err'); break; }
            save_step($id, 'result', ['decision' => $dec, 'at' => date('c'), 'note' => clean_str($_POST['note'] ?? '', 1000), 'by' => $me['name']]);
            log_activity($id, 'result_published', $dec, $aid);
            flash('Result published. The applicant can see it now.');
            break;

        case 'result_undo':
            if (!empty($d['registration']['paid'])) { flash('The registration fee has been paid — undo that payment first before withdrawing the result.', 'err'); break; }
            save_step($id, 'result', null);
            save_step($id, 'registration', null); // an unpaid registration attempt belongs to the withdrawn offer
            log_activity($id, 'result_withdrawn', '', $aid);
            flash('Result withdrawn.');
            break;

        case 'cbcat_reattempt':
            $c = $d['cbcat'] ?? [];
            if (!in_array($c['status'] ?? '', ['disqualified', 'completed'], true)) { flash('Nothing to reset.', 'err'); break; }
            save_step($id, 'cbcat', ['status' => null, 'attempt' => (int) ($c['attempt'] ?? 1)]);
            if (($d['interview']['status'] ?? '') !== 'completed') save_step($id, 'interview', null);
            log_activity($id, 'cbcat_reattempt_allowed', 'after attempt ' . ($c['attempt'] ?? 1), $aid);
            flash('The applicant can take the CBCAT again.');
            break;

        case 'crm_resend':
            crm_queue($row, !empty($d['details']['submitted']) ? 'details' : 'signup');
            log_activity($id, 'crm_resend', '', $aid);
            flash('Lead sent to the CRM again — see the CRM section below for the result.');
            break;

        case 'note':
            $n = clean_str($_POST['note'] ?? '', 500);
            if ($n !== '') { log_activity($id, 'note', $n, $aid); flash('Note added.'); }
            break;
        // there is deliberately no "delete": applicants (leads) can never be deleted from the admin panel
    }
    redirect($back);
}

/* ---------------- view ---------------- */
$d = app_data($row);
$de = $d['details'] ?? [];
$c = $d['cbcat'] ?? [];
$iv = $d['interview'] ?? [];
$res = $d['result'] ?? [];
$attempt = (int) ($c['attempt'] ?? 1);
$viol = db()->prepare('SELECT * FROM cbcat_violations WHERE applicant_id = ? ORDER BY attempt DESC, id');
$viol->execute([$id]);
$violations = $viol->fetchAll();
$log = db()->prepare('SELECT l.*, a.name admin FROM activity_log l LEFT JOIN admins a ON a.id = l.admin_id WHERE l.applicant_id = ? ORDER BY l.created_at DESC, l.id DESC LIMIT 200');
$log->execute([$id]);
$crm = db()->prepare('SELECT * FROM crm_leads WHERE applicant_id = ? ORDER BY id DESC');
$crm->execute([$id]);
$crmRows = $crm->fetchAll();

$kv = function (array $pairs) {
    echo '<dl class="cp-kv">';
    foreach ($pairs as $k => $v) echo '<div><dt>' . h($k) . '</dt><dd>' . ($v === '' || $v === null ? '<span class="cp-muted">—</span>' : h($v)) . '</dd></div>';
    echo '</dl>';
};
$badge = fn(bool $done, string $txt) => '<span class="cp-pill ' . ($done ? 'cp-pill--ok' : '') . '">' . h($txt) . '</span>';

page_start($row['name'], $me);
?>
<?php
$na = next_action($row);
$loc = implode(', ', array_unique(array_filter([$de['city'] ?? '', $de['district'] ?? '', $de['state'] ?? ''])));
$warnNow = count(array_filter($violations, fn($x) => (int) $x['attempt'] === $attempt));
$stepDate = [
    'details' => $de['at'] ?? null, 'fee' => $d['fee']['at'] ?? null, 'profiling' => $d['profiling']['at'] ?? null, 'video' => $d['video']['at'] ?? null,
    'cbcat' => $c['at'] ?? null, 'interview' => $iv['at'] ?? ($iv['slot'] ?? null), 'result' => $res['at'] ?? null,
];
$timeline = step_timeline($row);
$logRows = $log->fetchAll();
?>
<p class="cp-crumbs"><a href="applicants.php">← Applicants</a></p>

<section class="cp-card cp-profile">
  <div class="cp-profile-main">
    <span class="cp-avatar cp-avatar--lg"><?= h(initials($row['name'])) ?></span>
    <div>
      <h1><?= h($de['name'] ?? $row['name']) ?></h1>
      <p class="cp-muted"><?= h(cfg('programs')[$row['program']]['label'] ?? $row['program']) ?> · Applicant #<?= (int) $row['id'] ?></p>
      <div class="cp-contact">
        <a class="cp-btn cp-btn--small" href="tel:+91<?= h($row['phone']) ?>">📞 +91 <?= h($row['phone']) ?></a>
        <a class="cp-btn cp-btn--small" href="https://wa.me/91<?= h($row['phone']) ?>" target="_blank" rel="noopener">WhatsApp</a>
        <a class="cp-btn cp-btn--small" href="mailto:<?= h($row['email']) ?>">✉ <?= h($row['email']) ?></a>
        <?php if (!empty($de['parentPhone'])): ?><a class="cp-btn cp-btn--small" href="tel:+91<?= h($de['parentPhone']) ?>">Parent: <?= h($de['parentPhone']) ?></a><?php endif; ?>
      </div>
    </div>
  </div>
  <div class="cp-profile-side">
    <span class="cp-stage cp-stage--<?= h($row['stage']) ?>"><?= h(stage_label($row['stage'])) ?></span>
    <small><?= (int) $row['steps_done'] ?> of <?= journey_closed($d) ? STEP_COUNT - 1 : STEP_COUNT ?> steps done</small>
  </div>

  <dl class="cp-facts">
    <div><dt>Location</dt><dd><?= $loc !== '' ? h($loc) : '—' ?></dd></div>
    <div><dt>Class 12</dt><dd><?= !empty($de['pct12']) ? h($de['pct12']) . '%' . (!empty($de['board']) ? ' · ' . h($de['board']) : '') : '—' ?></dd></div>
    <div><dt>Fee</dt><dd><?= !empty($d['fee']['paid']) ? '<span class="cp-yes">✓ Paid ₹' . number_format((float) $d['fee']['amount']) . '</span>' : '<span class="cp-pend">Not paid</span>' ?></dd></div>
    <div><dt>CBCAT</dt><dd><?= match ($c['status'] ?? '') {
        'completed' => '<b>' . (int) ($c['score'] ?? 0) . '</b> / ' . (int) ($c['total'] ?? 100) . ($warnNow ? ' · ⚠ ' . $warnNow . ' warning' . ($warnNow > 1 ? 's' : '') : ''),
        'exempt' => '<span class="cp-yes">Exempt</span>', 'in_test' => '<span class="cp-pend">Taking it now</span>',
        'disqualified' => '<span class="cp-no">Disqualified</span>', default => '—' } ?></dd></div>
    <div><dt>Interview</dt><dd><?= match ($iv['status'] ?? '') { 'completed' => '<span class="cp-yes">✓ Done</span>' . (!empty($iv['rating']) ? ' · ' . h($iv['rating']) . '/5' : ''), 'scheduled' => h(date('d M, g:i A', strtotime($iv['slot']))), default => '—' } ?></dd></div>
    <div><dt>Result</dt><dd><?= match ($res['decision'] ?? '') { 'accepted' => '<span class="cp-yes">Accepted</span>', 'waitlist' => '<span class="cp-pend">Waitlist</span>', 'rejected' => '<span class="cp-no">Not selected</span>', default => '—' } ?></dd></div>
    <?php if (offer_accepted($d)): ?><div><dt>Registration fee</dt><dd><?= !empty($d['registration']['paid']) ? '<span class="cp-yes">✓ Paid ₹' . number_format((float) $d['registration']['amount']) . '</span>' : '<span class="cp-pend">Not paid</span>' ?></dd></div><?php endif; ?>
    <div><dt>Source</dt><dd><?php if (!empty($row['influencer_id']) && ($refInf = influencer_by_id((int) $row['influencer_id']))): ?><a href="influencer.php?id=<?= (int) $refInf['id'] ?>"><?= h($refInf['name']) ?></a> <small class="cp-muted">(<?= h($refInf['code']) ?>)</small><?php else: ?>Direct<?php endif; ?></dd></div>
    <div><dt>Signed up</dt><dd><?= h(dt($row['created_at'], 'd M Y')) ?></dd></div>
    <div><dt>Last login</dt><dd><?= h(ago($row['last_login_at'])) ?></dd></div>
  </dl>

</section>

<?php if ($na): ?>
  <a class="cp-nextaction" href="#sec-<?= h($na[1]) ?>"><span>Next action</span><b><?= h($na[0]) ?></b><em>Go to section ↓</em></a>
<?php elseif ($row['stage'] !== 'done'): ?>
  <div class="cp-nextaction cp-nextaction--wait"><span>Status</span><b>Waiting for the student to complete “<?= h(STEP_TITLES[current_step($d)]) ?>”</b></div>
<?php endif; ?>


<section class="cp-card cp-journey">
  <div class="cp-cardhead"><h2>Application journey</h2><small class="cp-muted">Every step with the exact date and time, and how long it took after the previous one</small></div>
  <ol class="cp-jsteps">
    <li class="is-done"><span class="cp-jdot">✓</span><div><b>Signed up</b><small><?= h(dt($row['created_at'])) ?></small><em><?= !empty($row['influencer_id']) ? 'via ' . h($refInf['name'] ?? $row['referral_code']) . "'s link" : 'came directly' ?></em></div></li>
    <?php $prev = $row['created_at']; foreach ($timeline as $t): if (!empty($t['na'])) continue; ?>
      <li class="<?= $t['done'] ? 'is-done' : ($t['blocked'] ? 'is-blocked' : ($t['current'] ? 'is-now' : '')) ?>">
        <span class="cp-jdot"><?= $t['done'] ? '✓' : ($t['blocked'] ? '✕' : $t['n']) ?></span>
        <div><a href="#sec-<?= $t['id'] ?>"><b><?= $t['n'] ?>. <?= h($t['title']) ?></b></a>
          <small><?= $t['at'] ? h(dt($t['at'])) : ($t['blocked'] ? 'Disqualified' : ($t['current'] ? 'In progress — waiting since ' . h(ago($prev)) : ($t['done'] ? 'Done (time not recorded)' : 'Not reached yet'))) ?></small>
          <?php if ($t['at'] && $prev): ?><em data-tip="Time between the previous step and this one">took <?= h(duration_between($prev, $t['at'])) ?></em><?php endif; ?>
          <?php if ($t['note'] !== ''): ?><em><?= h($t['note']) ?></em><?php endif; ?>
        </div>
      </li>
    <?php if ($t['at']) $prev = $t['at']; endforeach; ?>
  </ol>
</section>

<div class="cp-grid">
<div class="cp-col">

  <section class="cp-card" id="sec-details"><h2>1. Student details <?= $badge(step_done('details', $d), step_done('details', $d) ? 'Submitted ' . dt($de['at'] ?? null, 'd M') : 'Not submitted') ?></h2>
    <?php $kv([
        'Full name' => $de['name'] ?? $row['name'], 'Date of birth' => $de['dob'] ?? '', 'Gender' => $de['gender'] ?? '', 'Email' => $de['email'] ?? $row['email'],
        'State' => $de['state'] ?? '', 'District' => $de['district'] ?? '', 'City' => $de['city'] ?? '',
        'Parent / guardian' => trim(($de['parentName'] ?? '') . (!empty($de['parentRelation']) ? " ({$de['parentRelation']})" : '')), 'Parent mobile' => $de['parentPhone'] ?? '', 'Parent email' => $de['parentEmail'] ?? '',
        'School' => $de['school'] ?? '', 'Board' => $de['board'] ?? '', 'Stream' => $de['stream'] ?? '', 'Class 12 passing' => $de['year12'] ?? '',
        'Class 12 %' => $de['pct12'] ?? '', 'Class 10 %' => $de['pct10'] ?? '',
    ]); ?>
  </section>

  <section class="cp-card" id="sec-fee"><h2>2. Application fee <?= $badge(!empty($d['fee']['paid']), !empty($d['fee']['paid']) ? 'Paid' : 'Not paid') ?></h2>
    <?php if (!empty($d['fee']['paid'])): $kv(['Amount' => '₹' . number_format((float) $d['fee']['amount']) . (!empty($d['fee']['discount']) ? ' (₹' . number_format((float) $d['fee']['discount']) . ' referral discount' . (!empty($d['fee']['coupon']) ? ', code ' . $d['fee']['coupon'] : '') . ')' : ''), 'Reference' => $d['fee']['txn'] ?? '', 'Razorpay order' => $d['fee']['order'] ?? '', 'Method' => $d['fee']['method'] ?? '', 'Date' => dt($d['fee']['at'] ?? null), 'Confirmed by' => $d['fee']['by'] ?? 'Online']); ?>
      <form method="post" onsubmit="return confirm('Remove this payment?')"><?= csrf_field() ?><input type="hidden" name="do" value="fee_undo"><button class="cp-btn cp-btn--small">Undo payment</button></form>
    <?php elseif (step_unlocked('fee', $d)): ?>
      <form method="post" class="cp-inline">
        <?= csrf_field() ?><input type="hidden" name="do" value="fee_paid">
        <label>Amount (₹)<input type="number" name="amount" value="<?= fee_due($row, 'fee') ?>" min="0" required></label>
        <label>Method<select name="method"><option>UPI</option><option>Bank transfer</option><option>Cash</option><option>Card</option><option>Other</option></select></label>
        <label>Reference / UTR<input name="ref" placeholder="Transaction ID"></label>
        <button class="cp-btn cp-btn--primary">Mark fee as paid</button>
      </form>
    <?php else: ?><p class="cp-muted">Waiting for Student Details.</p><?php endif; ?>
  </section>

  <section class="cp-card" id="sec-profiling"><h2>3. Profiling form <?= $badge(step_done('profiling', $d), step_done('profiling', $d) ? 'Submitted' : 'Not submitted') ?></h2>
    <?php if ($d['profiling']): $p = $d['profiling']; ?>
      <h3>Why healthcare?</h3><p class="cp-text"><?= nl2br(h($p['why'] ?? '')) ?></p>
      <h3>Proudest achievement</h3><p class="cp-text"><?= nl2br(h($p['achievement'] ?? '')) ?></p>
      <?php $kv(['Activities' => implode(', ', $p['activities'] ?? []), 'International tracks' => implode(', ', $p['countries'] ?? []), 'Career goal' => $p['goal'] ?? '',
        'Languages' => $p['languages'] ?? '', 'NEET' => trim(($p['neet'] ?? '') . (!empty($p['neetScore']) ? " · score {$p['neetScore']}" : '')), 'Decision maker' => $p['influence'] ?? '', 'Heard about us' => $p['source'] ?? '']); ?>
    <?php else: ?><p class="cp-muted">Not started.</p><?php endif; ?>
  </section>

  <section class="cp-card" id="sec-video"><h2>4. Video essay <?= $badge(step_done('video', $d), step_done('video', $d) ? 'Submitted' : 'Not submitted') ?></h2>
    <?php if (!empty($d['video']['file'])): $v = $d['video']; ?>
      <video class="cp-video" controls preload="metadata" src="media.php?video=<?= $id ?>"></video>
      <?php $kv(['Method' => ($v['method'] ?? '') === 'record' ? 'Recorded in browser' : 'Uploaded', 'Duration' => !empty($v['duration']) ? round((float) $v['duration']) . ' sec' : '', 'Size' => round(($v['size'] ?? 0) / 1048576, 1) . ' MB', 'Submitted' => dt($v['at'] ?? null)]); ?>
      <a class="cp-btn cp-btn--small" href="media.php?video=<?= $id ?>&amp;download=1">Download video</a>
    <?php else: ?><p class="cp-muted">No video yet.</p><?php endif; ?>
  </section>

  <section class="cp-card" id="sec-cbcat"><h2>5. CBCAT test
    <?= $badge(step_done('cbcat', $d), match ($c['status'] ?? '') { 'completed' => 'Completed', 'exempt' => 'Exempt (Class 12 ≥ ' . cfg('cbcat_exempt_pct') . '%)', 'in_test' => 'In progress now', 'disqualified' => 'Disqualified', default => 'Not taken' }) ?></h2>
    <?php if (in_array($c['status'] ?? '', ['completed', 'disqualified', 'in_test'], true)):
        $paper = $c['paper'] ?? ($c['session']['paper'] ?? []);
        $ans = (array) ($c['answers'] ?? ($c['session']['answers'] ?? []));
        if ($paper):
            $sc = cbcat_score_paper($paper, $ans); // always recomputed from the stored paper + answer key
            $kv(['Score (admin only)' => $sc['correct'] . ' / ' . $sc['total'] . ' (' . round($sc['correct'] / max(1, $sc['total']) * 100) . '%)',
                'Attempted' => count($ans) . ' / ' . $sc['total'], 'Track' => CBCAT_TRACK_NAMES[$c['track'] ?? ''] ?? '—',
                'Attempt' => $attempt, 'Started' => dt($c['startedAt'] ?? null),
                'Finished' => ($c['status'] === 'in_test' ? 'In progress' : dt($c['at'] ?? null)) . (!empty($c['auto']) ? ' (time ran out)' : '')]); ?>
      <table class="cp-sectable">
        <thead><tr><th>Section</th><th>Correct</th><th>Attempted</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($sc['sections'] as $sk => $sv): ?>
          <tr><td><?= h(cbcat_section_name($sk, $c['track'] ?? null)) ?></td><td><b><?= $sv['correct'] ?></b> / <?= $sv['total'] ?></td><td><?= $sv['answered'] ?></td>
            <td><div class="cp-bar" data-tip="<?= round($sv['correct'] / max(1, $sv['total']) * 100) ?>% correct"><span style="width:<?= round($sv['correct'] / max(1, $sv['total']) * 100) ?>%"></span></div></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="cp-muted" style="font-size:.8rem">The student cannot see these marks. They appear on the student's page only after you publish the admission result.</p>
      <details class="cp-details"><summary>Show all <?= count($paper) ?> questions with the student's answers</summary>
        <?php $lastSec = null; foreach ($paper as $i => $it): $q = CBCAT_BANK[$it['id']] ?? null; if (!$q) continue;
            $a = $ans[(string) $i] ?? null;
            if ($q['s'] !== $lastSec): $lastSec = $q['s']; ?>
              <?= $i ? '</ol>' : '' ?><h3><?= h(cbcat_section_name($q['s'], $c['track'] ?? null)) ?></h3><ol class="cp-answers" start="<?= $i + 1 ?>">
            <?php endif; ?>
          <li class="<?= $a === null ? 'is-skip' : (cbcat_is_correct($it, $a) ? 'is-right' : 'is-wrong') ?>"><b><?= h($q['q']) ?></b>
            <span><?= $a === null ? 'Not answered' : 'Answered: ' . h($q['o'][$it['p'][(int) $a]] ?? '?') ?><?= !cbcat_is_correct($it, $a) ? ' · Correct: ' . h($q['o'][$q['a']]) : ' ✓' ?></span></li>
        <?php endforeach; ?>
        </ol>
      </details>
    <?php else: // test taken before the 100-question paper existed
            $kv(['Score' => ($c['score'] ?? '—') . ' / ' . ($c['total'] ?? 20) . ' (old 20-question demo test)', 'Answered' => ($c['answered'] ?? count($ans)) . ' / ' . ($c['total'] ?? 20),
                'Finished' => dt($c['at'] ?? null)]);
        endif; ?>
    <?php endif; ?>
    <?php if ($violations): ?>
      <h3>Proctoring violations</h3>
      <div class="cp-viol">
      <?php foreach ($violations as $vv): ?>
        <figure class="<?= (int) $vv['attempt'] !== $attempt ? 'is-old' : '' ?>">
          <?php if ($vv['snapshot']): ?><a href="media.php?snap=<?= (int) $vv['id'] ?>" target="_blank"><img src="media.php?snap=<?= (int) $vv['id'] ?>" alt="Snapshot" loading="lazy"></a><?php else: ?><div class="cp-nosnap">No image</div><?php endif; ?>
          <figcaption><b><?= h($vv['message']) ?></b><small>Attempt <?= (int) $vv['attempt'] ?> · <?= h(dt($vv['created_at'], 'd M, g:i:s A')) ?></small></figcaption>
        </figure>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?php if (in_array($c['status'] ?? '', ['disqualified', 'completed'], true)): ?>
      <form method="post" onsubmit="return confirm('Let this applicant take the CBCAT again? Their current result will be replaced.')"><?= csrf_field() ?><input type="hidden" name="do" value="cbcat_reattempt"><button class="cp-btn cp-btn--small">Allow a re-attempt</button></form>
    <?php endif; ?>
  </section>

  <section class="cp-card" id="sec-interview"><h2>6. Interview <?= $badge(($iv['status'] ?? '') === 'completed', match ($iv['status'] ?? '') { 'completed' => 'Completed', 'scheduled' => 'Scheduled', default => 'Not scheduled' }) ?></h2>
    <?php if (!empty($iv['slot'])) $kv(['Slot' => dt($iv['slot'], 'D d M Y, g:i A'), 'Meeting link' => $iv['link'] ?? '', 'Notes' => $iv['notes'] ?? '', 'Rating' => $iv['rating'] ?? '', 'By' => $iv['by'] ?? 'Booked by the student']); ?>
    <?php if (!empty($iv['link']) && ($iv['status'] ?? '') === 'scheduled'): ?><p style="margin:12px 0 0"><a class="cp-btn cp-btn--primary" href="<?= h($iv['link']) ?>" target="_blank" rel="noopener">Join interview</a> <small class="cp-muted" style="display:inline">The student was emailed this link and sees it on their page.</small></p>
    <?php elseif (($iv['status'] ?? '') === 'scheduled'): ?><div class="cp-nextaction" style="margin:12px 0 0"><span>Action needed</span><b>Create a Google Meet link for this interview and paste it below, then press Save. The student and the team are emailed automatically.</b></div><?php endif; ?>
    <?php if (step_unlocked('interview', $d) && ($iv['status'] ?? '') !== 'completed'): ?>
      <form method="post" class="cp-inline">
        <?= csrf_field() ?><input type="hidden" name="do" value="interview_schedule">
        <label>Date &amp; time<input type="datetime-local" name="slot" required value="<?= !empty($iv['slot']) ? h(date('Y-m-d\TH:i', strtotime($iv['slot']))) : '' ?>"></label>
        <label>Google Meet link <small>(create it in Google Meet / Calendar, paste it here)</small><input type="url" name="link" placeholder="https://meet.google.com/abc-defg-hij" value="<?= h($iv['link'] ?? '') ?>"></label>
        <button class="cp-btn cp-btn--primary"><?= ($iv['status'] ?? '') === 'scheduled' ? 'Save' : 'Schedule' ?></button>
      </form>
      <?php if (($iv['status'] ?? '') === 'scheduled'): ?>
      <form method="post" class="cp-form cp-form--tight">
        <?= csrf_field() ?><input type="hidden" name="do" value="interview_done">
        <label>Interview notes<textarea name="notes" rows="3" placeholder="Communication, motivation, fit…"></textarea></label>
        <label>Rating<select name="rating"><option value="">—</option><option>5</option><option>4</option><option>3</option><option>2</option><option>1</option></select></label>
        <button class="cp-btn cp-btn--primary">Mark interview completed</button>
      </form>
      <?php endif; ?>
    <?php elseif (!step_unlocked('interview', $d)): ?><p class="cp-muted">Available after the CBCAT.</p><?php endif; ?>
  </section>

  <section class="cp-card" id="sec-result"><h2>7. Admission result <?= $badge(!empty($res['decision']), ['accepted' => 'Accepted', 'waitlist' => 'Waitlisted', 'rejected' => 'Not selected'][$res['decision'] ?? ''] ?? 'Pending') ?></h2>
    <?php if (!empty($res['decision'])): $kv(['Decision' => ucfirst($res['decision']), 'Published' => dt($res['at'] ?? null), 'Note' => $res['note'] ?? '', 'By' => $res['by'] ?? '']); ?>
      <?php if (offer_accepted($d)): ?><p><a class="cp-btn cp-btn--small" href="../offer-letter.php?id=<?= (int) $row['id'] ?>" target="_blank" rel="noopener">View / download offer letter</a></p><?php endif; ?>
      <form method="post" onsubmit="return confirm('Withdraw this result? The applicant will see \'under review\' again.')"><?= csrf_field() ?><input type="hidden" name="do" value="result_undo"><button class="cp-btn cp-btn--small">Withdraw result</button></form>
    <?php elseif (step_unlocked('result', $d)): ?>
      <form method="post" class="cp-inline" onsubmit="return confirm('Publish this result? The applicant will see it immediately.')">
        <?= csrf_field() ?><input type="hidden" name="do" value="result">
        <label>Decision<select name="decision" required><option value="">Choose…</option><option value="accepted">Accepted — offer</option><option value="waitlist">Waitlist</option><option value="rejected">Not selected</option></select></label>
        <label>Internal note<input name="note" placeholder="Optional"></label>
        <button class="cp-btn cp-btn--primary">Publish result</button>
      </form>
    <?php else: ?><p class="cp-muted">Available after the interview is completed.</p><?php endif; ?>
  </section>

  <?php $reg = $d['registration'] ?? []; ?>
  <section class="cp-card" id="sec-registration"><h2>8. Registration fee <?= $badge(!empty($reg['paid']), !empty($reg['paid']) ? 'Paid' : (offer_accepted($d) ? 'Not paid' : 'Only after an offer')) ?></h2>
    <?php if (!empty($reg['paid'])): $kv(['Amount' => '₹' . number_format((float) $reg['amount']), 'Reference' => $reg['txn'] ?? '', 'Order' => $reg['order'] ?? '', 'Method' => $reg['method'] ?? '', 'Admission round' => !empty($reg['round']) ? 'Round ' . (int) $reg['round'] : '', 'Date' => dt($reg['at'] ?? null), 'Confirmed by' => $reg['by'] ?? 'Online']); ?>
      <form method="post" onsubmit="return confirm('Remove this registration fee payment?')"><?= csrf_field() ?><input type="hidden" name="do" value="registration_undo"><button class="cp-btn cp-btn--small">Undo payment</button></form>
    <?php elseif (offer_accepted($d)): ?>
      <p class="cp-muted">₹<?= number_format(fee_amount('registration')) ?> to confirm the seat. The student can pay online from their application page; record an offline payment here.</p>
      <form method="post" class="cp-inline">
        <?= csrf_field() ?><input type="hidden" name="do" value="registration_paid">
        <label>Amount (₹)<input type="number" name="amount" value="<?= fee_amount('registration') ?>" min="0" required></label>
        <label>Method<select name="method"><option>UPI</option><option>Bank transfer</option><option>Cash</option><option>Card</option><option>Cheque / DD</option><option>Other</option></select></label>
        <label>Reference / UTR<input name="ref" placeholder="Transaction ID"></label>
        <button class="cp-btn cp-btn--primary">Mark registration fee as paid</button>
      </form>
    <?php else: ?><p class="cp-muted">Only for applicants who are accepted (offer of admission).</p><?php endif; ?>
  </section>
</div>

<aside class="cp-col cp-col--side">
  <section class="cp-card"><h2>Add a note</h2>
    <form method="post" class="cp-form cp-form--tight"><?= csrf_field() ?><input type="hidden" name="do" value="note">
      <textarea name="note" rows="3" maxlength="500" placeholder="Call notes, follow-ups…" required></textarea><button class="cp-btn">Save note</button></form>
  </section>

  <section class="cp-card"><h2>CRM (ExtraaEdge)</h2>
    <?php if (!$crmRows): ?><p class="cp-muted">No lead sent yet.</p><?php endif; ?>
    <ul class="cp-list">
    <?php foreach ($crmRows as $l): ?>
      <li><span class="cp-pill <?= $l['ok'] ? 'cp-pill--ok' : 'cp-pill--err' ?>"><?= $l['ok'] ? 'Sent' : 'Not sent' ?></span> <?= h(ucfirst($l['stage'])) ?> · <?= h(dt($l['created_at'], 'd M, g:i A')) ?>
        <?php if (!$l['ok']): ?><small><?= h(mb_substr((string) $l['response'], 0, 140)) ?> (<?= (int) $l['attempts'] ?> tries)</small><?php endif; ?></li>
    <?php endforeach; ?>
    </ul>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="do" value="crm_resend"><button class="cp-btn cp-btn--small">Send lead to CRM again</button></form>
  </section>

  <section class="cp-card"><h2>Activity <small class="cp-muted"><?= count($logRows) ?></small></h2>
    <div class="cp-chips cp-chips--sm" data-logfilter>
      <a href="#" class="is-on" data-f="">All</a><a href="#" data-f="step">Steps</a><a href="#" data-f="test">CBCAT</a><a href="#" data-f="login">Logins</a><a href="#" data-f="admin">By admins</a>
    </div>
    <ul class="cp-timeline" data-loglist>
    <?php foreach ($logRows as $l): ?>
      <li class="<?= $l['action'] === 'note' ? 'is-note' : '' ?>" data-kind="<?= h(activity_kind($l['action'], (bool) $l['admin_id'])) ?>"><b><?= h(activity_label($l['action'])) ?></b><?= $l['details'] !== '' ? ' — ' . h($l['details']) : '' ?>
        <small><?= h(dt($l['created_at'], 'd M, g:i A')) ?><?= $l['admin'] ? ' · ' . h($l['admin']) : '' ?></small></li>
    <?php endforeach; ?>
    </ul>
  </section>
</aside>
</div>
<?php page_end();
