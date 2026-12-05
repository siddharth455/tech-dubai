<?php
/* Applicants list: search, filters, action queues, sorting, CSV export. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();

$q = clean_str($_GET['q'] ?? '', 100);
$stage = (string) ($_GET['stage'] ?? '');
$program = (string) ($_GET['program'] ?? '');
$queue = (string) ($_GET['queue'] ?? '');
$minSteps = (int) ($_GET['min_steps'] ?? 0);
$inf = (string) ($_GET['inf'] ?? ''); // consultant id, or 'direct' / 'any'
$from = (string) ($_GET['from'] ?? '');
$to = (string) ($_GET['to'] ?? '');
$sort = (string) ($_GET['sort'] ?? 'new');
$page = max(1, (int) ($_GET['page'] ?? 1));
$per = 25;

$where = [];
$args = [];
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $q) . '%';
    $where[] = "(name LIKE ? OR phone LIKE ? OR email LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.city')) LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.state')) LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(details, '$.school')) LIKE ?)";
    array_push($args, $like, $like, $like, $like, $like, $like);
}
$stages = array_merge(STEP_IDS, ['done', 'disqualified']);
if (in_array($stage, $stages, true)) { $where[] = 'stage = ?'; $args[] = $stage; }
if (isset(cfg('programs')[$program])) { $where[] = 'program = ?'; $args[] = $program; }
if ($qs = queue_sql($queue)) $where[] = $qs; else $queue = '';
if ($minSteps >= 1 && $minSteps <= STEP_COUNT) $where[] = 'steps_done >= ' . $minSteps; else $minSteps = 0;
if ($inf === 'direct') $where[] = 'influencer_id IS NULL';
elseif ($inf === 'any') $where[] = 'influencer_id IS NOT NULL';
elseif (ctype_digit($inf)) { $where[] = 'influencer_id = ?'; $args[] = (int) $inf; }
else $inf = '';
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where[] = 'created_at >= ?'; $args[] = $from . ' 00:00:00'; }
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $where[] = 'created_at <= ?'; $args[] = $to . ' 23:59:59'; }
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$sorts = [
    'new'      => ['Newest first', 'created_at DESC'],
    'old'      => ['Oldest first', 'created_at ASC'],
    'active'   => ['Recently active', 'updated_at DESC'],
    'name'     => ['Name A–Z', 'name ASC'],
    'progress' => ['Most progress', 'steps_done DESC, updated_at DESC'],
    'pct12'    => ['Class 12 % (high–low)', "CAST(JSON_UNQUOTE(JSON_EXTRACT(details, '$.pct12')) AS DECIMAL(5,2)) DESC"],
    'score'    => ['CBCAT score (high–low)', "CAST(JSON_EXTRACT(cbcat, '$.score') AS DECIMAL(5,2)) DESC"],
];
if (!isset($sorts[$sort])) $sort = 'new';

/* CSV export of the current filter */
if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare("SELECT * FROM applicants $w ORDER BY {$sorts[$sort][1]}");
    $st->execute($args);
    log_activity(null, 'admin_export', 'CSV export', (int) $me['id']);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="applicants-' . date('Y-m-d-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['ID', 'Name', 'Mobile', 'Email', 'Programme', 'Stage', 'Steps done', 'Signed up', 'Last login', 'DOB', 'Gender', 'State', 'District', 'City',
        'School', 'Board', 'Stream', 'Year 12', 'Class 12 %', 'Class 10 %', 'Parent', 'Parent mobile', 'Fee paid', 'Fee ref', 'Video', 'CBCAT status', 'CBCAT score',
        'CBCAT warnings', 'Interview', 'Interview slot', 'Result', 'Referred by (code)']);
    $vc = db()->prepare('SELECT COUNT(*) FROM cbcat_violations WHERE applicant_id = ? AND attempt = ?');
    while ($r = $st->fetch()) {
        $d = app_data($r);
        $de = $d['details'] ?? [];
        $c = $d['cbcat'] ?? [];
        $vc->execute([$r['id'], (int) ($c['attempt'] ?? 1)]);
        $cell = fn($s) => preg_match('/^[=+\-@]/', (string) $s) ? "'" . $s : (string) $s;
        fputcsv($out, array_map($cell, [
            $r['id'], $r['name'], $r['phone'], $r['email'], program_short($r['program']), stage_label($r['stage']), $r['steps_done'],
            $r['created_at'], $r['last_login_at'], $de['dob'] ?? '', $de['gender'] ?? '', $de['state'] ?? '', $de['district'] ?? '', $de['city'] ?? '',
            $de['school'] ?? '', $de['board'] ?? '', $de['stream'] ?? '', $de['year12'] ?? '', $de['pct12'] ?? '', $de['pct10'] ?? '',
            trim(($de['parentName'] ?? '') . ' ' . (!empty($de['parentRelation']) ? "({$de['parentRelation']})" : '')), $de['parentPhone'] ?? '',
            !empty($d['fee']['paid']) ? 'Yes' : 'No', $d['fee']['txn'] ?? '', !empty($d['video']['submitted']) ? 'Yes' : 'No',
            $c['status'] ?? '', isset($c['score']) ? $c['score'] . '/' . ($c['total'] ?? 20) : '', $c ? $vc->fetchColumn() : '',
            $d['interview']['status'] ?? '', $d['interview']['slot'] ?? '', $d['result']['decision'] ?? '', $r['referral_code'] ?? '',
        ]));
    }
    fclose($out);
    exit;
}

$cnt = db()->prepare("SELECT COUNT(*) FROM applicants $w");
$cnt->execute($args);
$total = (int) $cnt->fetchColumn();
$pages = max(1, (int) ceil($total / $per));
$page = min($page, $pages);
$st = db()->prepare("SELECT * FROM applicants $w ORDER BY {$sorts[$sort][1]}, id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
$st->execute($args);
$rows = $st->fetchAll();
$viol = db()->prepare('SELECT COUNT(*) FROM cbcat_violations WHERE applicant_id = ? AND attempt = ?');

$state = ['q' => $q, 'stage' => $stage, 'program' => $program, 'queue' => $queue, 'min_steps' => $minSteps ?: '', 'inf' => $inf, 'from' => $from, 'to' => $to, 'sort' => $sort === 'new' ? '' : $sort];
$url = fn(array $over) => '?' . http_build_query(array_filter(array_merge($state, $over), fn($v) => $v !== '' && $v !== null && $v !== 0));
$filtered = $q || $stage || $program || $queue || $minSteps || $inf || $from || $to;
$infList = db()->query('SELECT id, name, code FROM influencers ORDER BY name')->fetchAll();
$infNames = array_column($infList, null, 'id');

$queueCounts = [];
foreach (['fee_pending', 'to_schedule', 'scheduled', 'awaiting', 'disqualified'] as $qq) {
    if ($qq === 'fee_pending' && cfg('payment_mode') === 'demo') continue;
    $queueCounts[$qq] = (int) db()->query('SELECT COUNT(*) FROM applicants WHERE ' . queue_sql($qq))->fetchColumn();
}

page_start('Applicants', $me);
?>
<div class="ad-pagehead">
  <div><h1>Applicants</h1><p class="ad-muted"><?= $total ?> <?= $filtered ? 'matching' : 'in total' ?><?= $queue ? ' · ' . h(queue_label($queue)) : '' ?><?= $minSteps ? " · completed at least $minSteps step" . ($minSteps > 1 ? 's' : '') : '' ?></p></div>
  <div class="ad-pagehead-actions"><a class="ad-btn" href="<?= h($url(['export' => 'csv', 'page' => null])) ?>">Export <?= $filtered ? 'these' : 'all' ?> (CSV)</a></div>
</div>

<div class="ad-chips">
  <a href="<?= h($url(['queue' => '', 'page' => null])) ?>" class="<?= $queue === '' ? 'is-on' : '' ?>">All</a>
  <?php foreach ($queueCounts as $qq => $n): ?>
    <a href="<?= h($url(['queue' => $queue === $qq ? '' : $qq, 'page' => null])) ?>" class="<?= $queue === $qq ? 'is-on' : '' ?> <?= $n ? 'has-items' : '' ?>"><?= h(queue_label($qq)) ?> <b><?= $n ?></b></a>
  <?php endforeach; ?>
</div>

<form class="ad-filters" method="get">
  <?php if ($queue): ?><input type="hidden" name="queue" value="<?= h($queue) ?>"><?php endif; ?>
  <?php if ($minSteps): ?><input type="hidden" name="min_steps" value="<?= $minSteps ?>"><?php endif; ?>
  <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search name, mobile, email, city, state or school">
  <select name="stage" aria-label="Stage"><option value="">Any stage</option><?php foreach ($stages as $s): ?><option value="<?= $s ?>" <?= $stage === $s ? 'selected' : '' ?>><?= h(stage_label($s)) ?></option><?php endforeach; ?></select>
  <select name="inf" aria-label="Source"><option value="">Any source</option><option value="any" <?= $inf === 'any' ? 'selected' : '' ?>>Via any consultant</option><option value="direct" <?= $inf === 'direct' ? 'selected' : '' ?>>Came directly</option><?php foreach ($infList as $ii): ?><option value="<?= (int) $ii['id'] ?>" <?= $inf === (string) $ii['id'] ? 'selected' : '' ?>><?= h($ii['name'] . ' (' . $ii['code'] . ')') ?></option><?php endforeach; ?></select>
  <select name="program" aria-label="Programme"><option value="">Any programme</option><?php foreach (cfg('programs') as $kk => $p): ?><option value="<?= $kk ?>" <?= $program === $kk ? 'selected' : '' ?>><?= h(program_short($kk)) ?></option><?php endforeach; ?></select>
  <label>Signed up from <input type="date" name="from" value="<?= h($from) ?>"></label>
  <label>to <input type="date" name="to" value="<?= h($to) ?>"></label>
  <select name="sort" aria-label="Sort"><?php foreach ($sorts as $kk => [$label]): ?><option value="<?= $kk ?>" <?= $sort === $kk ? 'selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select>
  <button class="ad-btn ad-btn--primary">Apply</button>
  <?php if ($filtered || $sort !== 'new'): ?><a class="ad-btn" href="applicants.php">Clear</a><?php endif; ?>
</form>

<div class="ad-card ad-table-wrap">
  <table class="ad-table ad-table--list">
    <thead><tr><th>Applicant</th><th>Programme · location</th><th>Class 12</th><th>Progress <small>(hover a dot for the date)</small></th><th>CBCAT</th><th>Interview · result</th><th>Next action</th><th>Signed up</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="8" class="ad-empty"><?= $filtered ? 'No applicants match these filters.' : 'No applicants yet.' ?></td></tr><?php endif; ?>
    <?php foreach ($rows as $r):
        $d = app_data($r);
        $de = $d['details'] ?? [];
        $c = $d['cbcat'] ?? [];
        $iv = $d['interview'] ?? [];
        $res = $d['result']['decision'] ?? '';
        $na = next_action($r);
        $warn = 0;
        if ($c) { $viol->execute([$r['id'], (int) ($c['attempt'] ?? 1)]); $warn = (int) $viol->fetchColumn(); }
        $loc = implode(', ', array_filter([$de['city'] ?? '', $de['state'] ?? '']));
    ?>
      <tr data-href="applicant.php?id=<?= (int) $r['id'] ?>">
        <td><div class="ad-who"><span class="ad-avatar"><?= h(initials($r['name'])) ?></span><span><a href="applicant.php?id=<?= (int) $r['id'] ?>"><b><?= h($r['name']) ?></b></a><small data-tip="<?= h($r['email']) ?>"><?= h($r['phone']) ?></small><?php if (!empty($r['influencer_id'])): ?><a class="ad-refbadge" href="influencer.php?id=<?= (int) $r['influencer_id'] ?>" data-tip="Came through this influencer's link">via <?= h($infNames[$r['influencer_id']]['name'] ?? $r['referral_code']) ?></a><?php endif; ?></span></div></td>
        <td><b class="ad-prog"><?= h(program_short($r['program'])) ?></b><small><?= $loc !== '' ? h($loc) : '—' ?></small></td>
        <td class="ad-num"><?= isset($de['pct12']) && $de['pct12'] !== '' ? h($de['pct12']) . '%' : '<span class="ad-dash">—</span>' ?></td>
        <td><span class="ad-stage ad-stage--<?= h($r['stage']) ?>"><?= h(stage_label($r['stage'])) ?></span><?= step_dots($r) ?><small class="ad-laststep"><?= (int) $r['steps_done'] ?>/<?= STEP_COUNT ?> · last step <?= h(ago(last_step_at($r))) ?></small></td>
        <td class="ad-nowrap"><?php
            echo match ($c['status'] ?? '') {
                'completed' => '<b>' . (int) ($c['score'] ?? 0) . '</b>/' . (int) ($c['total'] ?? 20),
                'exempt' => '<span class="ad-yes">Exempt</span>',
                'in_test' => '<span class="ad-pend">In progress</span>',
                'disqualified' => '<span class="ad-no">Disqualified</span>',
                default => '<span class="ad-dash">—</span>',
            };
            if ($warn) echo ' <small class="ad-warncount" data-tip="Proctoring warnings">⚠ ' . $warn . '</small>';
        ?></td>
        <td><?= match ($iv['status'] ?? '') { 'completed' => '<span class="ad-yes">✓ Interviewed</span>', 'scheduled' => h(date('d M, g:i A', strtotime($iv['slot']))), default => '<span class="ad-dash">—</span>' } ?><br><?= match ($res) { 'accepted' => '<span class="ad-yes">Accepted</span>', 'waitlist' => '<span class="ad-pend">Waitlist</span>', 'rejected' => '<span class="ad-no">Not selected</span>', default => '' } ?></td>
        <td><?= $na ? '<span class="ad-action">' . h($na[0]) . '</span>' : '<small class="ad-muted">Waiting on student</small>' ?></td>
        <td><span data-tip="<?= h(dt($r['created_at'])) ?>"><?= h(ago($r['created_at'])) ?></span><small>active <?= h(ago($r['updated_at'])) ?></small></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<?php if ($pages > 1): ?>
<nav class="ad-pager">
  <?php if ($page > 1): ?><a class="ad-btn" href="<?= h($url(['page' => $page - 1])) ?>">← Previous</a><?php endif; ?>
  <span>Page <?= $page ?> of <?= $pages ?></span>
  <?php if ($page < $pages): ?><a class="ad-btn" href="<?= h($url(['page' => $page + 1])) ?>">Next →</a><?php endif; ?>
</nav>
<?php endif; ?>
<?php page_end();
