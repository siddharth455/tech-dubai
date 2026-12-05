<?php
/*
 * Consultant (partner) panel shared code: login guard and page layout.
 * Consultants see their own link, clicks and the students who came through it — never contact details.
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/applicant.php';
require __DIR__ . '/../lib/referral.php';
require __DIR__ . '/../lib/panel.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

set_exception_handler(function (Throwable $e) {
    app_log('partner panel error', ['page' => $_SERVER['SCRIPT_NAME'] ?? '', 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
    http_response_code(500);
    echo '<!doctype html><meta charset="utf-8"><title>Error</title><body style="font-family:sans-serif;padding:40px"><h1>Something went wrong</h1><p>Please try again in a moment.</p><p><a href="index.php">Back</a></p>';
});

start_session();

function partner(): ?array
{
    static $p = false;
    if ($p !== false) return $p;
    $id = (int) ($_SESSION['partner_id'] ?? 0);
    if (!$id || (time() - (int) ($_SESSION['partner_seen'] ?? 0)) > 12 * 3600) { $p = null; return null; }
    $p = influencer_by_id($id);
    // must be the same, still-active consultant this session was created for
    if (!$p || !$p['active'] || !hash_equals((string) ($_SESSION['partner_code'] ?? ''), $p['code'])) $p = null;
    if ($p) $_SESSION['partner_seen'] = time();
    return $p;
}

function require_partner(): array
{
    $p = partner();
    if (!$p) {
        unset($_SESSION['partner_id'], $_SESSION['partner_code']);
        redirect('login.php');
    }
    return $p;
}

function partner_page_start(string $title, ?array $p = null): void
{
    $f = flash();
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow"><title>' . h($title) . ' · Career Buddy College+ Partners</title>';
    echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Outfit:wght@400;500;600;700&display=swap"><link rel="icon" href="../assets/images/cbc-logo-mark.png"><link rel="stylesheet" href="../admin/admin.css?v=' . filemtime(__DIR__ . '/../admin/admin.css') . '"></head><body class="is-partner">';
    echo '<header class="ad-top"><a class="ad-brand" href="index.php"><img src="../assets/images/cbc-logo-mark.png" alt=""><span>Career Buddy College<b>+</b> <em>Partner panel</em></span></a>';
    if ($p) {
        $cur = basename($_SERVER['SCRIPT_NAME'] ?? '');
        echo '<nav class="ad-nav"><a href="index.php"' . ($cur === 'index.php' ? ' class="is-on"' : '') . '>My dashboard</a><a href="account.php"' . ($cur === 'account.php' ? ' class="is-on"' : '') . '>Account</a>';
        echo '<span class="ad-me">' . h($p['name']) . '</span><form method="post" action="logout.php">' . csrf_field() . '<button class="ad-link">Log out</button></form></nav>';
    }
    echo '</header><main class="ad-main">';
    if ($f) echo '<div class="ad-flash ad-flash--' . h($f[1]) . '">' . h($f[0]) . '</div>';
}

function partner_page_end(): void
{
    echo '</main><div class="ad-tip" id="adTip" role="tooltip" hidden></div><script src="../admin/admin.js?v=' . filemtime(__DIR__ . '/../admin/admin.js') . '"></script><script src="partner.js?v=' . filemtime(__DIR__ . '/partner.js') . '"></script></body></html>';
}

/** what a consultant may see about a student: first name + initial, programme, city, progress — no phone/email */
function partner_student_name(string $name): string
{
    $p = preg_split('/\s+/', trim($name)) ?: [];
    return ($p[0] ?? '') . (count($p) > 1 ? ' ' . mb_substr(end($p), 0, 1) . '.' : '');
}
