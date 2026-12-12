<?php
/*
 * Admin panel shared code: login guard, CSRF protection, page layout.
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/otp.php';
require __DIR__ . '/../lib/crm.php';
require __DIR__ . '/../lib/applicant.php';
require __DIR__ . '/../lib/referral.php';
require __DIR__ . '/../lib/mailer.php';
require __DIR__ . '/../lib/panel.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

set_exception_handler(function (Throwable $e) {
    app_log('admin error', ['page' => $_SERVER['SCRIPT_NAME'] ?? '', 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
    http_response_code(500);
    $why = db_problem($e);
    echo '<!doctype html><meta charset="utf-8"><title>Error</title><body style="font-family:sans-serif;padding:40px"><h1>Something went wrong</h1>'
        . ($why ? '<p style="background:#fdecec;border:1px solid #f5cdcd;padding:12px 16px;border-radius:8px;max-width:760px"><b>Database problem:</b> ' . h($why) . '</p>' : '')
        . '<p>The error was logged in storage/logs/app.log.</p><p><a href="index.php">Back to dashboard</a></p>';
});

start_session();

/*
 * Admin roles. 'admin' = full access. 'sub' = sub user: a limited account for team members.
 * Permissions are one list per role — to change what a sub user may do, edit its 'perms' below
 * (keys: dashboard, applicants, consultants, activity, crm, admins, settings, sample).
 */
const ADMIN_ROLES = [
    'admin' => ['label' => 'Admin',    'desc' => 'Full access, including admin accounts and settings', 'perms' => ['*']],
    'sub'   => ['label' => 'Sub user', 'desc' => 'Dashboard, applicants, activity and CRM leads — no consultants, admin accounts or settings',
                'perms' => ['dashboard', 'applicants', 'activity', 'crm']],
];

/** which permission each admin page needs (pages not listed: any logged-in admin) */
const ADMIN_PAGE_PERMS = [
    'index.php' => 'dashboard', 'applicants.php' => 'applicants', 'applicant.php' => 'applicants', 'media.php' => 'applicants',
    'influencers.php' => 'influencers', 'influencer.php' => 'influencers', 'activity.php' => 'activity', 'crm.php' => 'crm',
    'settings.php' => 'settings', 'sample.php' => 'sample',
    // admins.php is open to everyone: sub users see only "change your password" there
];

function role_label(string $role): string { return ADMIN_ROLES[$role]['label'] ?? ucfirst($role); }

function admin_can(?array $a, string $perm): bool
{
    if (!$a) return false;
    $perms = ADMIN_ROLES[$a['role'] ?? 'admin']['perms'] ?? [];
    return in_array('*', $perms, true) || in_array($perm, $perms, true);
}

/** the first page this admin may open (a sub user without the dashboard lands on applicants) */
function admin_home(array $a): string
{
    foreach (['index.php' => 'dashboard', 'applicants.php' => 'applicants', 'activity.php' => 'activity', 'crm.php' => 'crm'] as $page => $perm) {
        if (admin_can($a, $perm)) return $page;
    }
    return 'admins.php';
}

function admin(): ?array
{
    static $a = false;
    if ($a !== false) return $a;
    $id = (int) ($_SESSION['admin_id'] ?? 0);
    if (!$id || (time() - (int) ($_SESSION['admin_seen'] ?? 0)) > 8 * 3600) { $a = null; return null; }
    $st = db()->prepare('SELECT id, username, name, role FROM admins WHERE id = ?');
    $st->execute([$id]);
    $a = $st->fetch() ?: null;
    // the session must belong to this exact admin (an id alone could be reused after an account is deleted)
    if ($a && !hash_equals((string) ($_SESSION['admin_user'] ?? ''), $a['username'])) $a = null;
    if ($a) $_SESSION['admin_seen'] = time();
    return $a;
}

function require_admin(): array
{
    $a = admin();
    if (!$a) {
        if ((int) db()->query('SELECT COUNT(*) FROM admins')->fetchColumn() === 0) redirect('setup.php');
        redirect('login.php?next=' . rawurlencode($_SERVER['REQUEST_URI'] ?? ''));
    }
    // role check for this page
    $perm = ADMIN_PAGE_PERMS[basename($_SERVER['SCRIPT_NAME'] ?? '')] ?? null;
    if ($perm !== null && !admin_can($a, $perm)) {
        if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'index.php') redirect(admin_home($a));
        http_response_code(403);
        page_start('No access', $a);
        echo '<section class="cp-card cp-emptystate"><h2>You don’t have access to this page</h2><p class="cp-muted">Your account is a <b>' . h(role_label($a['role'] ?? '')) . '</b>. Ask a full admin if you need access.</p><a class="cp-btn cp-btn--primary" href="' . h(admin_home($a)) . '">Go back</a></section>';
        page_end();
        exit;
    }
    return $a;
}

/** small line icons for the sidebar (24×24, stroke = currentColor) */
function nav_icon(string $name): string
{
    $p = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'applicants' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'influencers' => '<path d="m3 11 18-5v12L3 14v-3z"/><path d="M11.6 16.8a3 3 0 1 1-5.8-1.6"/>',
        'activity' => '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
        'crm' => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
        'admins' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'sample' => '<path d="M9 3h6"/><path d="M10 3v6L4.5 18.5A2 2 0 0 0 6.2 21.5h11.6a2 2 0 0 0 1.7-3L14 9V3"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
    ][$name] ?? '';
    return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}

function page_start(string $title, ?array $admin = null): void
{
    $ver = filemtime(__DIR__ . '/admin.css');
    $f = flash();
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . ' · CBC Admissions Admin</title>';
    echo '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&display=swap">';
    echo '<link rel="icon" href="../assets/images/cbc-logo-mark.png"><link rel="stylesheet" href="admin.css?v=' . $ver . '"></head>';

    if (!$admin) { // login / first-time setup: centred card, no navigation
        echo '<body class="cp-authpage"><a class="cp-authbrand" href="../index.php"><img src="../assets/images/cbc-logo-mark.png" alt=""><span>Career Buddy College<b>+</b></span></a><main class="cp-main">';
        if ($f) echo '<div class="cp-flash cp-flash--' . h($f[1]) . '">' . h($f[0]) . '</div>';
        return;
    }

    $cur = basename($_SERVER['SCRIPT_NAME'] ?? '');
    // little counters on the menu so nothing waiting is missed
    $todo = 0;
    foreach (['to_schedule', 'awaiting', 'fee_pending'] as $qq) {
        if ($qq === 'fee_pending' && cfg('payment_mode') === 'demo') continue;
        $todo += (int) db()->query('SELECT COUNT(*) FROM applicants WHERE ' . queue_sql($qq))->fetchColumn();
    }
    $crmFail = (int) db()->query('SELECT COUNT(*) FROM crm_leads WHERE ok = 0')->fetchColumn();
    $all = [
        ['index.php', 'Dashboard', 'dashboard', [], 0, ''],
        ['applicants.php', 'Applicants', 'applicants', ['applicant.php', 'media.php'], $todo, 'waiting for your action'],
        ['influencers.php', 'Consultants', 'influencers', ['influencer.php'], 0, ''],
        ['activity.php', 'Activity', 'activity', [], 0, ''],
        ['crm.php', 'CRM leads', 'crm', [], $crmFail, 'not sent to the CRM yet'],
        ['admins.php', 'Admins', 'admins', [], 0, ''],
        ['settings.php', 'Settings', 'settings', [], 0, ''],
    ];
    if (is_local()) $all[] = ['sample.php', 'Sample data', 'sample', [], 0, ''];
    $items = [];
    foreach ($all as $it) {
        if ($it[0] === 'admins.php') { if (!admin_can($admin, 'admins')) $it[1] = 'My account'; $items[] = $it; continue; }
        if (admin_can($admin, ADMIN_PAGE_PERMS[$it[0]] ?? '')) $items[] = $it;
    }

    $GLOBALS['ad_shell'] = true;
    echo '<body class="cp-app"><aside class="cp-side" aria-label="Main menu">';
    echo '<a class="cp-brand" href="index.php"><img src="../assets/images/cbc-logo-mark.png" alt=""><span>Career Buddy College<b>+</b><em>Admissions admin</em></span></a>';
    echo '<nav class="cp-nav">';
    foreach ($items as [$href, $label, $icon, $also, $count, $countTip]) {
        $on = in_array($cur, array_merge([$href], $also), true);
        echo '<a href="' . $href . '"' . ($on ? ' class="is-on" aria-current="page"' : '') . '>' . nav_icon($icon) . '<span>' . h($label) . '</span>'
            . ($count ? '<b class="cp-navcount" data-tip="' . $count . ' ' . h($countTip) . '">' . $count . '</b>' : '') . '</a>';
    }
    echo '</nav>';
    echo '<div class="cp-sidefoot"><span class="cp-avatar">' . h(initials($admin['name'])) . '</span><span class="cp-sideme"><b>' . h($admin['name']) . '</b><small>' . h($admin['username']) . ' · ' . h(role_label($admin['role'] ?? 'admin')) . '</small></span>';
    echo '<form method="post" action="logout.php">' . csrf_field() . '<button class="cp-iconbtn" data-tip="Log out" aria-label="Log out">' . nav_icon('logout') . '</button></form></div>';
    echo '</aside><div class="cp-body">';
    echo '<header class="cp-topbar"><form class="cp-search" method="get" action="applicants.php" role="search"><input type="search" name="q" placeholder="Find a student — name, mobile or email" aria-label="Find a student" value="' . ($cur === 'applicants.php' ? h((string) ($_GET['q'] ?? '')) : '') . '"></form>';
    if (is_local()) echo '<span class="cp-envpill" data-tip="Demo payments allowed. OTP is shown on screen when WhatsApp is not configured.">Developer copy · localhost</span>';
    echo '<span class="cp-today">' . date('D, d M Y') . '</span></header>';
    echo '<main class="cp-main">';
    if ($f) echo '<div class="cp-flash cp-flash--' . h($f[1]) . '">' . h($f[0]) . '</div>';
}

function page_end(): void
{
    $app = !empty($GLOBALS['ad_shell']);
    echo '</main>' . ($app ? '</div>' : '') . '<div class="cp-tip" id="cpTip" role="tooltip" hidden></div><script src="admin.js?v=' . filemtime(__DIR__ . '/admin.js') . '"></script></body></html>';
}
/* ---------- shared bits for dashboard + list ---------- */

/** what the admissions team has to do next for an applicant (null = nothing, waiting on the student) */
function next_action(array $row): ?array
{
    $d = app_data($row);
    $c = $d['cbcat'] ?? [];
    $iv = $d['interview'] ?? [];
    switch ($row['stage']) {
        case 'fee':
            return cfg('payment_mode') === 'demo' ? null : ['Confirm fee payment', 'fee'];
        case 'interview':
            if (($iv['status'] ?? '') === 'scheduled') {
                if (strtotime($iv['slot']) < time()) return ['Mark interview done', 'interview'];
                return empty($iv['link']) ? ['Add Google Meet link', 'interview'] : ['Interview ' . date('d M, g:i A', strtotime($iv['slot'])), 'interview'];
            }
            return ['Schedule interview', 'interview'];
        case 'result':
            return ['Publish result', 'result'];
        case 'registration':
            return cfg('payment_mode') === 'demo' ? null : ['Confirm registration fee', 'registration'];
        case 'disqualified':
            return ['Review disqualification', 'cbcat'];
    }
    if (($c['status'] ?? '') === 'in_test') return ['Taking the test now', 'cbcat'];
    return null;
}

/** SQL conditions for the "needs action" queues (shared by dashboard counts and list filter) */
function queue_sql(string $q): ?string
{
    $ivStatus = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(interview, '$.status')), 'null')";
    return [
        'fee_pending'  => "stage = 'fee'",
        'to_schedule'  => "stage = 'interview' AND $ivStatus NOT IN ('scheduled', 'completed')",
        'scheduled'    => "stage = 'interview' AND $ivStatus = 'scheduled'",
        'awaiting'     => "stage = 'result'",
        'reg_pending'  => "stage = 'registration'",
        'disqualified' => "stage = 'disqualified'",
        'in_test'      => "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(cbcat, '$.status')), '') = 'in_test'",
    ][$q] ?? null;
}

function queue_label(string $q): string
{
    return ['fee_pending' => 'Fee to confirm', 'to_schedule' => 'Interview to schedule', 'scheduled' => 'Interview scheduled',
        'awaiting' => 'Result to publish', 'reg_pending' => 'Registration fee due', 'disqualified' => 'Disqualified', 'in_test' => 'Taking the test now'][$q] ?? $q;
}

function activity_label(string $a): string
{
    return [
        'signup' => 'Signed up', 'login' => 'Logged in', 'logout' => 'Logged out', 'login_failed' => 'Wrong password',
        'password_reset' => 'Reset password', 'details_submitted' => 'Submitted student details', 'fee_paid' => 'Paid the fee',
        'fee_marked_paid' => 'Fee confirmed by admin', 'fee_unmarked' => 'Fee payment removed', 'profiling_submitted' => 'Submitted profiling form',
        'video_submitted' => 'Uploaded video essay', 'cbcat_started' => 'Started the CBCAT', 'cbcat_submitted' => 'Finished the CBCAT',
        'cbcat_auto_submit' => 'CBCAT auto-submitted', 'cbcat_violation' => 'Proctoring warning', 'cbcat_disqualified' => 'Disqualified in CBCAT',
        'cbcat_exempt' => 'Exempted from CBCAT', 'cbcat_reattempt_allowed' => 'CBCAT re-attempt allowed', 'interview_booked' => 'Booked interview',
        'interview_scheduled' => 'Interview scheduled', 'interview_reschedule' => 'Asked to reschedule', 'interview_completed' => 'Interview completed',
        'result_published' => 'Result published', 'result_withdrawn' => 'Result withdrawn', 'crm_resend' => 'Lead re-sent to CRM', 'note' => 'Note',
        'admission_round_changed' => 'Admission round changed', 'influencer_added' => 'Consultant added', 'influencer_edited' => 'Consultant edited', 'influencer_paused' => 'Consultant paused',
        'influencer_activated' => 'Consultant activated', 'influencer_password_reset' => 'Consultant password reset',
        'consultant_paid' => 'Consultant payment recorded', 'consultant_payment_edited' => 'Consultant payment edited', 'consultant_payment_deleted' => 'Consultant payment removed',
        'registration_paid' => 'Paid the registration fee', 'registration_marked_paid' => 'Registration fee confirmed by admin',
        'registration_unmarked' => 'Registration fee payment removed', 'registration_pending' => 'Registration fee pending at bank',
        'registration_failed' => 'Registration fee payment failed', 'offer_letter_viewed' => 'Opened the offer letter',
        'email_interview_sent' => 'Interview alert emailed to admissions', 'email_student_interview' => 'Interview details emailed to student', 'email_failed' => 'Email could not be sent',
    ][$a] ?? ucfirst(str_replace('_', ' ', $a));
}

/** groups activity for the filters: step / test / login / admin / other */
function activity_kind(string $a, bool $byAdmin = false): string
{
    if ($byAdmin) return 'admin';
    if (in_array($a, ['signup', 'details_submitted', 'fee_paid', 'profiling_submitted', 'video_submitted', 'interview_booked', 'interview_reschedule', 'registration_paid', 'offer_letter_viewed'], true)) return 'step';
    if (str_starts_with($a, 'cbcat_')) return 'test';
    if (in_array($a, ['login', 'logout', 'login_failed', 'password_reset'], true)) return 'login';
    if (in_array($a, ['fee_marked_paid', 'fee_unmarked', 'registration_marked_paid', 'registration_unmarked', 'interview_scheduled', 'interview_completed', 'result_published', 'result_withdrawn', 'note', 'crm_resend'], true)) return 'admin';
    return 'other';
}
