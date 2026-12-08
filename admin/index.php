<?php
/* Dashboard: headline numbers, what needs doing, sign-ups over time, funnel, breakdowns, recent activity. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

$range = (int) ($_GET['range'] ?? 30);
if (!in_array($range, [7, 30, 90], true)) $range = 30;
$pdo = db();

/* ---------- headline numbers ---------- */
$k = $pdo->query("SELECT COUNT(*) total,
    SUM(created_at >= CURDATE()) today,
    SUM(created_at >= NOW() - INTERVAL 7 DAY) week,
    SUM(created_at >= NOW() - INTERVAL 14 DAY AND created_at < NOW() - INTERVAL 7 DAY) prev_week,
    SUM(steps_done >= 1) details, SUM(steps_done >= 2) paid, SUM(steps_done >= 5) tested,
    SUM(JSON_UNQUOTE(JSON_EXTRACT(result, '$.decision')) = 'accepted') offers,
    SUM(stage = 'disqualified') disq
    FROM applicants")->fetch();
$total = (int) $k['total'];
$pct = fn($a, $b) => $b ? round($a / $b * 100) : 0;
$wk = (int) $k['week'];
$pw = (int) $k['prev_week'];
$delta = $wk - $pw;

$score = $pdo->query("SELECT AVG(CAST(JSON_EXTRACT(cbcat, '$.score') AS DECIMAL(5,2))) avg_score, COUNT(*) n
    FROM applicants WHERE JSON_UNQUOTE(JSON_EXTRACT(cbcat, '$.status')) = 'completed' AND JSON_EXTRACT(cbcat, '$.total') = 100")->fetch();

/* ---------- action queues ---------- */
$queues = [];
foreach (['fee_pending', 'to_schedule', 'scheduled', 'awaiting', 'in_test', 'disqualified'] as $q) {
    if ($q === 'fee_pending' && cfg('payment_mode') === 'demo') continue;
    $queues[$q] = (int) $pdo->query('SELECT COUNT(*) FROM applicants WHERE ' . queue_sql($q))->fetchColumn();
}
$crmFail = (int) $pdo->query('SELECT COUNT(*) FROM crm_leads WHERE ok = 0')->fetchColumn();

$upcoming = $pdo->query("SELECT id, name, phone, interview FROM applicants WHERE " . queue_sql('scheduled') . "
    ORDER BY JSON_UNQUOTE(JSON_EXTRACT(interview, '$.slot')) LIMIT 5")->fetchAll();

/* ---------- sign-ups per day ---------- */
$st = $pdo->prepare('SELECT DATE(created_at) d, COUNT(*) n FROM applicants WHERE created_at >= CURDATE() - INTERVAL ? DAY GROUP BY DATE(created_at)');
$st->execute([$range - 1]);
$byDay = $st->fetchAll(PDO::FETCH_KEY_PAIR);
$days = [];
$inRange = 0;
for ($i = $range - 1; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i day"));
    $n = (int) ($byDay[$d] ?? 0);
    $inRange += $n;
    $days[] = [date($range > 31 ? 'd M' : 'd M', strtotime($d)), $n, date('D d M', strtotime($d)) . ': ' . $n . ' sign-up' . ($n === 1 ? '' : 's')];
}

/* ---------- funnel ---------- */
$reach = $pdo->query('SELECT steps_done, COUNT(*) n FROM applicants GROUP BY steps_done')->fetchAll(PDO::FETCH_KEY_PAIR);
$atLeast = fn(int $s) => array_sum(array_map(fn($k, $v) => $k >= $s ? $v : 0, array_keys($reach), $reach));
$funnel = [['Signed up', $total, '100%', 'applicants.php']];
foreach ([1 => 'Student details', 2 => 'Fee paid', 3 => 'Profiling form', 4 => 'Video essay', 5 => 'CBCAT done', 6 => 'Interview done', 7 => 'Result out', 8 => 'Registration fee paid'] as $s => $label) {
    $n = $atLeast($s);
    $funnel[] = [$label, $n, $pct($n, $total) . '%', 'applicants.php?min_steps=' . $s];
}

/* ---------- breakdowns ---------- */
$progRows = [];
foreach ($pdo->query('SELECT program, COUNT(*) n FROM applicants GROUP BY program ORDER BY n DESC')->fetchAll() as $r) {
    $progRows[] = [program_short($r['program']), (int) $r['n'], $pct($r['n'], $total) . '%', 'applicants.php?program=' . urlencode($r['program'])];
}
// top consultants by students referred (+ how many came directly)
$infRows = [];
foreach ($pdo->query('SELECT i.id, i.name, i.code, COUNT(a.id) n FROM influencers i LEFT JOIN applicants a ON a.influencer_id = i.id GROUP BY i.id ORDER BY n DESC, i.name LIMIT 6')->fetchAll() as $r) {
    $infRows[] = [$r['name'] . ' · ' . $r['code'], (int) $r['n'], $pct($r['n'], $total) . '%', 'influencer.php?id=' . (int) $r['id']];
}
$directN = (int) $pdo->query('SELECT COUNT(*) FROM applicants WHERE influencer_id IS NULL')->fetchColumn();
$stateRows = [];
foreach ($pdo->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(details, '$.state')) s, COUNT(*) n FROM applicants
    WHERE JSON_UNQUOTE(JSON_EXTRACT(details, '$.state')) IS NOT NULL AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.state')) NOT IN ('', 'null')
    GROUP BY s ORDER BY n DESC, s LIMIT 8")->fetchAll() as $r) {
    $stateRows[] = [$r['s'], (int) $r['n'], '', 'applicants.php?q=' . urlencode($r['s'])];
}
$scoreRows = [];
// 100-question paper: bands of 10 marks (tests taken on the old 20-question demo are left out)
$buckets = [];
for ($b = 0; $b < 100; $b += 10) $buckets[$b . '–' . ($b + 9 + ($b === 90 ? 1 : 0))] = 0;
foreach ($pdo->query("SELECT CAST(JSON_EXTRACT(cbcat, '$.score') AS UNSIGNED) s FROM applicants
    WHERE JSON_UNQUOTE(JSON_EXTRACT(cbcat, '$.status')) IN ('completed', 'disqualified') AND JSON_EXTRACT(cbcat, '$.total') = 100")->fetchAll(PDO::FETCH_COLUMN) as $s) {
    $b = min(90, intdiv((int) $s, 10) * 10);
    $buckets[$b . '–' . ($b + 9 + ($b === 90 ? 1 : 0))]++;
}
$scoreCols = [];
foreach ($buckets as $label => $n) $scoreCols[] = [$label, $n, "Score $label out of 100: $n student" . ($n === 1 ? '' : 's')];
$violRows = [];
$violNames = ['look_away' => 'Looked away', 'voice' => 'Talking detected', 'no_face' => 'Face not visible', 'multi_face' => 'Another person', 'tab_switch' => 'Switched tab',
    'focus_lost' => 'Left the window', 'fullscreen_exit' => 'Left full-screen', 'music' => 'Music / TV', 'long_noise' => 'Long loud noise', 'reload' => 'Reloaded page', 'camera_off' => 'Camera off', 'noise' => 'Noise'];
foreach ($pdo->query('SELECT type, COUNT(*) n FROM cbcat_violations GROUP BY type ORDER BY n DESC LIMIT 8')->fetchAll() as $r) {
    $violRows[] = [$violNames[$r['type']] ?? $r['type'], (int) $r['n']];
}

/* ---------- recent ---------- */
$recentSignups = $pdo->query('SELECT id, name, phone, program, stage, created_at FROM applicants ORDER BY created_at DESC, id DESC LIMIT 6')->fetchAll();
$activity = $pdo->query("SELECT l.*, a.name app_name, ad.name admin_name FROM activity_log l
    LEFT JOIN applicants a ON a.id = l.applicant_id LEFT JOIN admins ad ON ad.id = l.admin_id
    WHERE l.applicant_id IS NOT NULL AND l.action NOT IN ('logout', 'login') ORDER BY l.created_at DESC, l.id DESC LIMIT 12")->fetchAll();

page_start('Dashboard', $me);
?>
<div class="cp-pagehead">
  <div><h1>Dashboard</h1><p class="cp-muted">Admissions 2027 · updated <?= date('d M Y, g:i A') ?></p></div>
  <div class="cp-pagehead-actions">
    <?php if (is_local()): ?><a class="cp-btn" href="sample.php">Sample data</a><?php endif; ?>
    <a class="cp-btn" href="applicants.php?export=csv">Export all (CSV)</a>
    <a class="cp-btn cp-btn--primary" href="applicants.php">All applicants →</a>
  </div>
</div>

<?php if ($total === 0): ?>
  <div class="cp-card cp-emptystate">
    <h2>No applications yet</h2>
    <p class="cp-muted">As soon as students sign up on the application page, they appear here with their progress through all 7 steps.</p>
    <?php if (is_local()): ?><p><a class="cp-btn cp-btn--primary" href="sample.php">Load sample applicants to preview the dashboard</a></p><?php endif; ?>
  </div>
<?php endif; ?>

<section class="cp-kpis">
  <div class="cp-kpi cp-kpi--hero">
    <small>Total applicants</small>
    <b><?= number_format($total) ?></b>
    <span class="cp-delta <?= $delta > 0 ? 'is-up' : ($delta < 0 ? 'is-down' : '') ?>"><?= $delta > 0 ? '▲' : ($delta < 0 ? '▼' : '•') ?> <?= $wk ?> this week · <?= $delta >= 0 ? '+' : '' ?><?= $delta ?> vs last week</span>
  </div>
  <div class="cp-kpi"><small>New today</small><b><?= (int) $k['today'] ?></b><span><?= $wk ?> in the last 7 days</span></div>
  <div class="cp-kpi"><small>Fee paid</small><b><?= (int) $k['paid'] ?></b><span><?= $pct($k['paid'], $total) ?>% of sign-ups</span></div>
  <div class="cp-kpi"><small>CBCAT completed</small><b><?= (int) $k['tested'] ?></b><span><?= $score['n'] ? 'Avg score ' . round((float) $score['avg_score'], 1) . ' / 100' : 'No scores yet' ?></span></div>
  <div class="cp-kpi"><small>Offers made</small><b><?= (int) $k['offers'] ?></b><span><?= (int) $k['disq'] ?> disqualified in test</span></div>
</section>

<section class="cp-row cp-row--2-1">
  <div class="cp-card">
    <div class="cp-cardhead">
      <h2>Sign-ups per day</h2>
      <div class="cp-seg" role="group" aria-label="Date range">
        <?php foreach ([7, 30, 90] as $r): ?><a href="?range=<?= $r ?>" class="<?= $range === $r ? 'is-on' : '' ?>"><?= $r ?> days</a><?php endforeach; ?>
      </div>
    </div>
    <p class="cp-muted cp-cardsub"><?= $inRange ?> sign-up<?= $inRange === 1 ? '' : 's' ?> in the last <?= $range ?> days</p>
    <?= chart_columns($days, 'Sign-ups per day', 'Sign-ups') ?>
  </div>
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Needs your action</h2></div>
    <ul class="cp-queue">
      <?php foreach ($queues as $q => $n): ?>
        <li class="<?= $n ? 'has-items' : '' ?>"><a href="applicants.php?queue=<?= $q ?>"><span><?= h(queue_label($q)) ?></span><b><?= $n ?></b></a></li>
      <?php endforeach; ?>
      <li class="<?= $crmFail ? 'has-items is-warn' : '' ?>"><a href="crm.php?failed=1"><span>CRM leads not sent</span><b><?= $crmFail ?></b></a></li>
    </ul>
    <?php if ($upcoming): ?>
      <h3 class="cp-subhead">Upcoming interviews</h3>
      <ul class="cp-mini">
        <?php foreach ($upcoming as $u): $iv = jdecode($u['interview']); ?>
          <li><a href="applicant.php?id=<?= (int) $u['id'] ?>"><b><?= h($u['name']) ?></b><span class="<?= strtotime($iv['slot']) < time() ? 'is-late' : '' ?>"><?= h(date('D d M, g:i A', strtotime($iv['slot']))) ?></span></a></li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </div>
</section>

<section class="cp-row cp-row--2">
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Application funnel</h2></div>
    <p class="cp-muted cp-cardsub">How many applicants have completed each step (click a step to see them)</p>
    <?= chart_bars($funnel, max(1, $total), 'No applicants yet.') ?>
  </div>
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Consultants</h2><a href="influencers.php">Manage</a></div>
    <p class="cp-muted cp-cardsub">Students who came through each influencer's link · <?= $directN ?> came directly</p>
    <?= chart_bars($infRows, max(1, $total), 'No consultants yet — add them from the Consultants page.') ?>
    <h3 class="cp-subhead">Programmes</h3>
    <?= chart_bars($progRows, max(1, $total)) ?>
    <h3 class="cp-subhead">Top states</h3>
    <?= chart_bars($stateRows, null, 'States appear once students fill in Student Details.') ?>
  </div>
</section>

<section class="cp-row cp-row--2">
  <div class="cp-card">
    <div class="cp-cardhead"><h2>CBCAT scores</h2></div>
    <p class="cp-muted cp-cardsub"><?= $score['n'] ? $score['n'] . ' completed · average ' . round((float) $score['avg_score'], 1) . ' / 100' : 'Scores appear once students finish the test' ?></p>
    <?= chart_columns($scoreCols, 'Students by CBCAT score', 'Students') ?>
  </div>
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Proctoring warnings</h2></div>
    <p class="cp-muted cp-cardsub">What the AI invigilator flagged most often</p>
    <?= chart_bars($violRows, null, 'No warnings recorded yet.') ?>
  </div>
</section>

<section class="cp-row cp-row--2">
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Latest sign-ups</h2><a href="applicants.php">View all</a></div>
    <?php if (!$recentSignups): ?><p class="cp-muted">None yet.</p><?php endif; ?>
    <ul class="cp-people">
      <?php foreach ($recentSignups as $r): ?>
        <li><a href="applicant.php?id=<?= (int) $r['id'] ?>">
          <span class="cp-avatar"><?= h(initials($r['name'])) ?></span>
          <span class="cp-people-main"><b><?= h($r['name']) ?></b><small><?= h(program_short($r['program'])) ?> · <?= h($r['phone']) ?></small></span>
          <span class="cp-stage cp-stage--<?= h($r['stage']) ?>"><?= h(stage_label($r['stage'])) ?></span>
          <small class="cp-people-time"><?= h(ago($r['created_at'])) ?></small>
        </a></li>
      <?php endforeach; ?>
    </ul>
  </div>
  <div class="cp-card">
    <div class="cp-cardhead"><h2>Recent activity</h2><a href="activity.php">See all activity →</a></div>
    <?php if (!$activity): ?><p class="cp-muted">Nothing yet.</p><?php endif; ?>
    <ul class="cp-feed">
      <?php foreach ($activity as $a): ?>
        <li class="cp-feed--<?= h(explode('_', $a['action'])[0]) ?>">
          <a href="applicant.php?id=<?= (int) $a['applicant_id'] ?>"><b><?= h($a['app_name'] ?? 'Deleted applicant') ?></b></a>
          <?= h(mb_strtolower(activity_label($a['action']))) ?><?= $a['admin_name'] ? ' <small>by ' . h($a['admin_name']) . '</small>' : '' ?>
          <small class="cp-feed-time"><?= h(ago($a['created_at'])) ?></small>
        </li>
      <?php endforeach; ?>
    </ul>
  </div>
</section>
<?php page_end();
