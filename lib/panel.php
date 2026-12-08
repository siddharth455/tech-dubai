<?php
/*
 * Shared helpers for the admin panel (admin/) and the influencer panel (partner/):
 * redirects, CSRF protection, flash messages, labels, dates and the small charts.
 * Both panels style these with admin/admin.css.
 */
declare(strict_types=1);

function redirect(string $to): void { header('Location: ' . $to); exit; }

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'; }
function csrf_check(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Your session expired. Please go back and try again.');
    }
}

function flash(?string $msg = null, string $type = 'ok'): ?array
{
    if ($msg !== null) { $_SESSION['flash'] = [$msg, $type]; return null; }
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}

function stage_label(string $stage): string
{
    return [
        'details' => 'Student details', 'fee' => 'Fee pending', 'profiling' => 'Profiling', 'video' => 'Video essay',
        'cbcat' => 'CBCAT pending', 'interview' => 'Interview', 'result' => 'Awaiting result', 'registration' => 'Registration fee due', 'done' => 'Completed',
        'disqualified' => 'Disqualified',
    ][$stage] ?? $stage;
}

function program_short(string $p): string { return ['bsc' => 'BSc Nursing', 'gnm' => 'GNM', 'bpt' => 'BPT'][$p] ?? $p; }
function dt(?string $s, string $f = 'd M Y, g:i A'): string { return $s ? date($f, strtotime($s)) : '—'; }

function initials(string $name): string
{
    $p = preg_split('/\s+/', trim($name)) ?: [];
    return mb_strtoupper(mb_substr($p[0] ?? '?', 0, 1) . (count($p) > 1 ? mb_substr(end($p), 0, 1) : ''));
}

function ago(?string $dt): string
{
    if (!$dt) return '—';
    $s = time() - strtotime($dt);
    if ($s < 60) return 'just now';
    if ($s < 3600) return floor($s / 60) . ' min ago';
    if ($s < 86400) return floor($s / 3600) . ' h ago';
    if ($s < 7 * 86400) return floor($s / 86400) . ' d ago';
    return date('d M Y', strtotime($dt));
}

/**
 * Column chart (one series): [[label, value, tooltip], ...]. Bars ≤24px, 4px rounded tops, gridlines, hover tooltips,
 * plus a table view for screen readers / exact numbers.
 */
function chart_columns(array $points, string $title, string $unit = ''): string
{
    $max = max(1, ...array_map(fn($p) => $p[1], $points ?: [[0, 0]]));
    $step = $max <= 4 ? 1 : (int) ceil($max / 4);
    $top = $step * (int) ceil($max / $step);
    $n = count($points);
    $out = '<figure class="cp-chart" aria-label="' . h($title) . '"><div class="cp-cols" style="--n:' . $n . '">';
    $out .= '<div class="cp-grid-lines">';
    for ($v = $top; $v >= 0; $v -= $step) $out .= '<span style="bottom:' . ($v / $top * 100) . '%"><i>' . $v . '</i></span>';
    $out .= '</div><div class="cp-vbars">';
    $every = max(1, (int) ceil($n / 8));
    foreach ($points as $i => [$label, $val, $tip]) {
        $out .= '<div class="cp-vbar" tabindex="0" data-tip="' . h($tip) . '"><span class="cp-vbar-fill' . ($val ? '' : ' is-zero') . '" style="height:' . ($val / $top * 100) . '%"></span>'
            . '<em' . ((($n - 1 - $i) % $every === 0) ? '' : ' class="is-hidden"') . '>' . h($label) . '</em></div>'; // counted from the newest, so labels never collide
    }
    $out .= '</div></div>';
    $out .= '<details class="cp-tableview"><summary>Show as table</summary><table><tr><th>' . h($title) . '</th><th>' . h($unit ?: 'Count') . '</th></tr>';
    foreach ($points as [$label, $val, $tip]) $out .= '<tr><td>' . h($tip) . '</td><td>' . (int) $val . '</td></tr>';
    return $out . '</table></details></figure>';
}

/** Horizontal bar list (one series): [[label, value, extra text, link?], ...] */
function chart_bars(array $rows, ?int $max = null, string $empty = 'No data yet.'): string
{
    if (!$rows) return '<p class="cp-muted cp-empty-chart">' . h($empty) . '</p>';
    $max = $max ?? max(1, ...array_map(fn($r) => $r[1], $rows));
    $out = '<ul class="cp-hbars">';
    foreach ($rows as $r) {
        [$label, $val, $extra] = $r + [2 => ''];
        $href = $r[3] ?? null;
        $inner = '<span class="cp-hbar-label">' . h($label) . '</span><span class="cp-hbar-track"><span class="cp-hbar-fill" style="width:' . ($max ? max($val ? 1.5 : 0, $val / $max * 100) : 0) . '%"></span></span><span class="cp-hbar-val"><b>' . (int) $val . '</b>' . ($extra !== '' ? ' <small>' . h($extra) . '</small>' : '') . '</span>';
        $out .= '<li' . ($href ? '' : ' class="no-link" tabindex="0"') . ' data-tip="' . h($label . ': ' . $val . ($extra !== '' ? ' (' . $extra . ')' : '')) . '">' . ($href ? '<a href="' . h($href) . '">' . $inner . '</a>' : $inner) . '</li>';
    }
    return $out . '</ul>';
}

/** one dot per step: green = done (hover shows date/time), outlined = current step, grey = not reached */
function step_dots(array $row, bool $withDates = true): string
{
    $out = '<span class="cp-dots" aria-label="Step progress">';
    foreach (step_timeline($row) as $s) {
        if (!empty($s['na'])) continue; // registration fee: only for students who got an offer
        $cls = $s['done'] ? 'is-done' : ($s['blocked'] ? 'is-blocked' : ($s['current'] ? 'is-now' : ''));
        $tip = $s['n'] . '. ' . $s['title'] . ' — ' . ($s['done']
            ? 'done' . ($withDates && $s['at'] ? ' ' . date('d M Y, g:i A', strtotime($s['at'])) : '')
            : ($s['blocked'] ? 'disqualified' : ($s['current'] ? 'current step' : 'not reached')))
            . ($s['note'] !== '' && ($s['done'] || $s['current'] || $s['blocked']) ? ' · ' . $s['note'] : '');
        $out .= '<i class="' . $cls . '" data-tip="' . h($tip) . '" tabindex="0">' . $s['n'] . '</i>';
    }
    return $out . '</span>';
}

/** "3 d 4 h", "2 h 10 min", "5 min" between two datetimes */
function duration_between(string $from, string $to): string
{
    $s = max(0, strtotime($to) - strtotime($from));
    if ($s < 60) return 'under a minute';
    $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60);
    if ($d) return $d . ' d' . ($h ? " $h h" : '');
    if ($h) return $h . ' h' . ($m ? " $m min" : '');
    return $m . ' min';
}
