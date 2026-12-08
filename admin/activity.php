<?php
/*
 * Activity: one row per student showing only the latest step they reached.
 * A student moves to the top again only when they complete a new step.
 * (The full history of each student is on their own page.)
 */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

/* which activity counts as a step, and which step it belongs to (0 = signed up) */
const ACTIVITY_STEP = [
    'signup' => 0, 'details_submitted' => 1, 'fee_paid' => 2, 'fee_marked_paid' => 2, 'profiling_submitted' => 3, 'video_submitted' => 4,
    'cbcat_submitted' => 5, 'cbcat_auto_submit' => 5, 'cbcat_exempt' => 5, 'cbcat_disqualified' => 5,
    'interview_booked' => 6, 'interview_scheduled' => 6, 'interview_completed' => 6, 'result_published' => 7,
    'registration_paid' => 8, 'registration_marked_paid' => 8,
];

$q = clean_str($_GET['q'] ?? '', 100);
$step = (string) ($_GET['step'] ?? '');
$inf = (string) ($_GET['inf'] ?? '');
$from = (string) ($_GET['from'] ?? '');
$to = (string) ($_GET['to'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$per = 50;

$quote = fn(array $a) => "'" . implode("','", $a) . "'";
$stepActions = fn(int $n) => array_keys(array_filter(ACTIVITY_STEP, fn($v) => $v === $n));
$latest = "(SELECT l.*, ROW_NUMBER() OVER (PARTITION BY l.applicant_id ORDER BY l.created_at DESC, l.id DESC) rn
    FROM activity_log l WHERE l.applicant_id IS NOT NULL AND l.action IN (" . $quote(array_keys(ACTIVITY_STEP)) . ")) x";

$where = ['x.rn = 1'];
$args = [];
if ($step !== '' && ctype_digit($step) && (int) $step <= STEP_COUNT) $where[] = 'x.action IN (' . $quote($stepActions((int) $step)) . ')'; else $step = '';
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q) . '%';
    $where[] = '(a.name LIKE ? OR a.phone LIKE ? OR a.email LIKE ?)';
    array_push($args, $like, $like, $like);
}
if ($inf === 'any') $where[] = 'a.influencer_id IS NOT NULL';
elseif ($inf === 'direct') $where[] = 'a.influencer_id IS NULL';
elseif (ctype_digit($inf)) { $where[] = 'a.influencer_id = ?'; $args[] = (int) $inf; }
else $inf = '';
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where[] = 'x.created_at >= ?'; $args[] = $from . ' 00:00:00'; } else $from = '';
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $where[] = 'x.created_at <= ?'; $args[] = $to . ' 23:59:59'; } else $to = '';

$base = "FROM $latest JOIN applicants a ON a.id = x.applicant_id LEFT JOIN admins ad ON ad.id = x.admin_id LEFT JOIN influencers i ON i.id = a.influencer_id";
$w = 'WHERE ' . implode(' AND ', $where);
$cnt = db()->prepare("SELECT COUNT(*) $base $w");
$cnt->execute($args);
$total = (int) $cnt->fetchColumn();
$pages = max(1, (int) ceil($total / $per));
$page = min($page, $pages);
$st = db()->prepare("SELECT x.*, a.*, x.id log_id, x.created_at step_at, x.action step_action, x.details step_details, ad.name admin, i.name inf_name
    $base $w ORDER BY x.created_at DESC, x.id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$st->execute($args);
$rows = $st->fetchAll();

// how many students are sitting at each latest step (for the chips)
$chipCounts = db()->query("SELECT x.action, COUNT(*) n FROM $latest JOIN applicants a ON a.id = x.applicant_id WHERE x.rn = 1 GROUP BY x.action")->fetchAll(PDO::FETCH_KEY_PAIR);
$atStep = array_fill(0, STEP_COUNT + 1, 0); // 0 = signed up, 1..STEP_COUNT = steps
foreach ($chipCounts as $act => $n) $atStep[ACTIVITY_STEP[$act]] += (int) $n;

// today at a glance (students, not events)
$today = db()->query("SELECT
    COUNT(DISTINCT CASE WHEN action = 'signup' THEN applicant_id END) signups,
    COUNT(DISTINCT CASE WHEN action IN (" . $quote(array_keys(ACTIVITY_STEP)) . ") AND action <> 'signup' THEN applicant_id END) moved,
    COUNT(DISTINCT CASE WHEN action IN ('cbcat_submitted','cbcat_auto_submit') THEN applicant_id END) tests,
    COUNT(DISTINCT CASE WHEN action = 'result_published' THEN applicant_id END) results
    FROM activity_log WHERE created_at >= CURDATE() AND applicant_id IS NOT NULL")->fetch();

$infList = db()->query('SELECT id, name, code FROM influencers ORDER BY name')->fetchAll();
$state = ['q' => $q, 'step' => $step, 'inf' => $inf, 'from' => $from, 'to' => $to];
$url = fn(array $over) => '?' . http_build_query(array_filter(array_merge($state, $over), fn($v) => $v !== '' && $v !== null));
$filtered = $q !== '' || $step !== '' || $inf || $from || $to;
$stepName = fn(int $n) => $n === 0 ? 'Signed up' : $n . '. ' . STEP_TITLES[STEP_IDS[$n - 1]];

page_start('Activity', $me);
?>
<div class="cp-pagehead">
  <div><h1>Activity</h1><p class="cp-muted">Each student appears once, with the latest step they reached. A student moves to the top only when they complete a new step. Open a student to see their full history.</p></div>
</div>

<section class="cp-kpis">
  <div class="cp-kpi"><small>New sign-ups today</small><b><?= (int) $today['signups'] ?></b><span>students</span></div>
  <div class="cp-kpi"><small>Students who moved forward today</small><b><?= (int) $today['moved'] ?></b><span>completed at least one step</span></div>
  <div class="cp-kpi"><small>Finished the CBCAT today</small><b><?= (int) $today['tests'] ?></b><span>students</span></div>
  <div class="cp-kpi"><small>Results published today</small><b><?= (int) $today['results'] ?></b><span>students</span></div>
</section>

<div class="cp-chips">
  <a href="<?= h($url(['step' => '', 'page' => null])) ?>" class="<?= $step === '' ? 'is-on' : '' ?>">All students <b><?= array_sum($atStep) ?></b></a>
  <?php for ($n = 0; $n <= STEP_COUNT; $n++): ?>
    <a href="<?= h($url(['step' => (string) $n, 'page' => null])) ?>" class="<?= $step === (string) $n ? 'is-on' : '' ?> <?= $atStep[$n] ? 'has-items' : '' ?>" data-tip="Students whose latest step is: <?= h($stepName($n)) ?>"><?= h($stepName($n)) ?> <b><?= $atStep[$n] ?></b></a>
  <?php endfor; ?>
</div>

<form class="cp-filters" method="get">
  <?php if ($step !== ''): ?><input type="hidden" name="step" value="<?= h($step) ?>"><?php endif; ?>
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="Student name, mobile or email">
  <select name="inf" aria-label="Source"><option value="">Any source</option><option value="any" <?= $inf === 'any' ? 'selected' : '' ?>>Via any consultant</option><option value="direct" <?= $inf === 'direct' ? 'selected' : '' ?>>Came directly</option><?php foreach ($infList as $ii): ?><option value="<?= (int) $ii['id'] ?>" <?= $inf === (string) $ii['id'] ? 'selected' : '' ?>><?= h($ii['name'] . ' (' . $ii['code'] . ')') ?></option><?php endforeach; ?></select>
  <label>Latest step from <input type="date" name="from" value="<?= h($from) ?>"></label>
  <label>to <input type="date" name="to" value="<?= h($to) ?>"></label>
  <button class="cp-btn cp-btn--primary">Apply</button>
  <?php if ($filtered): ?><a class="cp-btn" href="activity.php">Clear</a><?php endif; ?>
</form>

<div class="cp-card cp-table-wrap">
  <table class="cp-table cp-table--list cp-acttable">
    <thead><tr><th>When</th><th>Student</th><th>Latest step</th><th>All steps</th><th>Source</th><th>Done by</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="6" class="cp-empty"><?= $filtered ? 'No students match these filters.' : 'No activity yet.' ?></td></tr><?php endif; ?>
    <?php $lastDay = ''; foreach ($rows as $r):
        $day = date('Y-m-d', strtotime($r['step_at']));
        $n = ACTIVITY_STEP[$r['step_action']];
        if ($day !== $lastDay): $lastDay = $day; ?>
        <tr class="cp-dayrow"><td colspan="6"><?= h($day === date('Y-m-d') ? 'Today' : ($day === date('Y-m-d', strtotime('-1 day')) ? 'Yesterday' : date('l, d M Y', strtotime($day)))) ?></td></tr>
      <?php endif; ?>
      <tr data-href="applicant.php?id=<?= (int) $r['applicant_id'] ?>#sec-<?= $n ? STEP_IDS[$n - 1] : 'details' ?>">
        <td class="cp-nowrap"><span data-tip="<?= h(dt($r['step_at'])) ?>"><?= h(date('g:i A', strtotime($r['step_at']))) ?></span><small><?= h(ago($r['step_at'])) ?></small></td>
        <td><div class="cp-who"><span class="cp-avatar"><?= h(initials($r['name'])) ?></span><span><a href="applicant.php?id=<?= (int) $r['applicant_id'] ?>"><b><?= h($r['name']) ?></b></a><small><?= h($r['phone']) ?> · <?= h(program_short($r['program'])) ?></small></span></div></td>
        <td><span class="cp-actkind cp-actkind--<?= $r['step_action'] === 'cbcat_disqualified' ? 'bad' : 'step' ?>"><?= $n ?: '★' ?></span><b><?= h(activity_label($r['step_action'])) ?></b><small><?= h($stepName($n)) ?><?= $r['step_details'] !== '' && $r['step_details'] !== null ? ' · ' . h(mb_strimwidth($r['step_details'], 0, 80, '…')) : '' ?></small></td>
        <td><?= step_dots($r) ?><small class="cp-laststep"><?= (int) $r['steps_done'] ?>/<?= STEP_COUNT ?> done · now: <?= h(stage_label($r['stage'])) ?></small></td>
        <td><?= $r['inf_name'] ? '<a class="cp-refbadge" href="influencer.php?id=' . (int) $r['influencer_id'] . '">via ' . h($r['inf_name']) . '</a>' : '<small class="cp-muted">Direct</small>' ?></td>
        <td><?= $r['admin'] ? h($r['admin']) . ' <small>(admin)</small>' : '<small class="cp-muted">Student</small>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($pages > 1): ?>
<nav class="cp-pager">
  <?php if ($page > 1): ?><a class="cp-btn" href="<?= h($url(['page' => $page - 1])) ?>">← Newer</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?></span>
  <?php if ($page < $pages): ?><a class="cp-btn" href="<?= h($url(['page' => $page + 1])) ?>">Older →</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php page_end();
