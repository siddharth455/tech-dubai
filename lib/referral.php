<?php
/*
 * Influencer referrals: lookups, attaching a referral at sign-up, links and stats.
 * The link capture itself lives in lib/referral_capture.php (included at the top of public pages).
 */
declare(strict_types=1);

require_once __DIR__ . '/referral_capture.php';

function influencer_by_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM influencers WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function influencer_by_code(string $code, bool $activeOnly = true): ?array
{
    $c = cbc_ref_normalize($code);
    if ($c === null) return null;
    $st = db()->prepare('SELECT * FROM influencers WHERE code = ?' . ($activeOnly ? ' AND active = 1' : ''));
    $st->execute([$c]);
    return $st->fetch() ?: null;
}

/** at sign-up: lock the remembered referral (if any) onto the new application. Never changes afterwards. */
function referral_attach(int $applicantId): ?array
{
    $code = cbc_ref_normalize($_COOKIE[CBC_REF_COOKIE] ?? '');
    if ($code === null) return null;
    $inf = influencer_by_code($code);
    if (!$inf) return null;
    $vid = preg_match('/^[a-f0-9]{32}$/', (string) ($_COOKIE['cbc_vid'] ?? '')) ? $_COOKIE['cbc_vid'] : null;
    $st = db()->prepare('UPDATE applicants SET influencer_id = ?, referral_code = ?, referred_at = NOW(), ref_visitor = ? WHERE id = ? AND influencer_id IS NULL');
    $st->execute([$inf['id'], $inf['code'], $vid, $applicantId]);
    if ($st->rowCount()) log_activity($applicantId, 'referred', 'Came through influencer link: ' . $inf['name'] . ' (' . $inf['code'] . ')');
    return $inf;
}

/** the links an influencer shares — always with their one permanent code */
function referral_links(string $code): array
{
    $base = cfg('base_url');
    return [
        'home'  => $base . '/?ref=' . rawurlencode($code),
        'apply' => $base . '/application.php?ref=' . rawurlencode($code),
    ];
}

/** suggest a unique code from the influencer's name, e.g. "Priya Sharma" → PRIYA27 */
function influencer_suggest_code(string $name): string
{
    $base = preg_replace('/[^A-Z]/', '', strtoupper(explode(' ', trim($name))[0] ?? '')) ?: 'CBC';
    $base = substr($base, 0, 8);
    for ($i = 0; $i < 50; $i++) {
        $code = $base . random_int(10, 99);
        if (!influencer_by_code($code, false)) return $code;
    }
    return $base . strtoupper(bin2hex(random_bytes(3)));
}

/**
 * People who opened the link. Every student who signed up came through the link, so each sign-up is one visitor;
 * browsers that opened the link but no student signed up from are added on top. (Several students can sign up from
 * one browser — e.g. at a counsellor's desk — which is why counting browsers alone can show fewer visitors than sign-ups.)
 * Older sign-ups saved before the browser was recorded are assumed to be among the recorded browsers.
 */
function influencer_visitors(?int $id = null): int
{
    $pdo = db();
    $wa = $id ? 'influencer_id = ' . (int) $id : 'influencer_id IS NOT NULL';
    $wc = $id ? 'c.influencer_id = ' . (int) $id : '1 = 1';
    $a = $pdo->query("SELECT COUNT(*) n, SUM(ref_visitor IS NULL) legacy FROM applicants WHERE $wa")->fetch();
    $other = (int) $pdo->query("SELECT COUNT(DISTINCT c.influencer_id, c.visitor) FROM referral_clicks c WHERE $wc AND NOT EXISTS
        (SELECT 1 FROM applicants a WHERE a.influencer_id = c.influencer_id AND a.ref_visitor = c.visitor)")->fetchColumn();
    return (int) $a['n'] + $other - min((int) $a['legacy'], $other);
}

/** funnel numbers for one influencer (or every influencer when $id is null) */
function influencer_stats(?int $id = null): array
{
    $pdo = db();
    $w = $id ? 'WHERE influencer_id = ' . (int) $id : 'WHERE influencer_id IS NOT NULL';
    $a = $pdo->query("SELECT COUNT(*) signups, SUM(steps_done >= 1) details, SUM(steps_done >= 2) paid, SUM(steps_done >= 5) tested,
        SUM(steps_done >= 6) interviewed, SUM(JSON_UNQUOTE(JSON_EXTRACT(result, '$.decision')) = 'accepted') offers,
        SUM(created_at >= NOW() - INTERVAL 7 DAY) week,
        SUM(steps_done >= 1) s1, SUM(steps_done >= 2) s2, SUM(steps_done >= 3) s3, SUM(steps_done >= 4) s4,
        SUM(steps_done >= 5) s5, SUM(steps_done >= 6) s6, SUM(steps_done >= 7) s7, SUM(steps_done >= 8) s8 FROM applicants $w")->fetch();
    $wc = $id ? 'WHERE influencer_id = ' . (int) $id : '';
    $c = $pdo->query("SELECT COUNT(*) clicks, COUNT(DISTINCT visitor) visitors, SUM(created_at >= NOW() - INTERVAL 7 DAY) week FROM referral_clicks $wc")->fetch();
    $n = fn($v) => (int) ($v ?? 0);
    return [
        'clicks' => $n($c['clicks']), 'visitors' => influencer_visitors($id), 'clicks_week' => $n($c['week']),
        'signups' => $n($a['signups']), 'signups_week' => $n($a['week']), 'details' => $n($a['details']), 'paid' => $n($a['paid']),
        'tested' => $n($a['tested']), 'interviewed' => $n($a['interviewed']), 'offers' => $n($a['offers']),
        'steps' => array_map(fn($k) => $n($a['s' . $k]), [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 7, 8 => 8]), // students who completed at least N steps
    ];
}

/** clicks and sign-ups per day for the last $days days */
function influencer_daily(int $id, int $days = 30): array
{
    $st = db()->prepare('SELECT DATE(created_at) d, COUNT(*) n FROM referral_clicks WHERE influencer_id = ? AND created_at >= CURDATE() - INTERVAL ? DAY GROUP BY d');
    $st->execute([$id, $days - 1]);
    $clicks = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $st = db()->prepare('SELECT DATE(created_at) d, COUNT(*) n FROM applicants WHERE influencer_id = ? AND created_at >= CURDATE() - INTERVAL ? DAY GROUP BY d');
    $st->execute([$id, $days - 1]);
    $signups = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i day"));
        $out[] = ['date' => $d, 'clicks' => (int) ($clicks[$d] ?? 0), 'signups' => (int) ($signups[$d] ?? 0)];
    }
    return $out;
}

/* ---------------- consultant earnings (MoU Annexure 1 — figures in config/config.php → consultant) ---------------- */

/** ₹ payout for one confirmed admission, by programme and admission round (1–6) */
function consultant_admission_payout(string $program, int $round): int
{
    return (int) (cfg('consultant.admission')[$program][$round] ?? 0);
}

/** "Rounds 1 & 2" for round 1 or 2, etc. */
function admission_round_label(int $round): string
{
    $a = $round % 2 ? $round : $round - 1;
    return 'Rounds ' . $a . ' & ' . ($a + 1);
}

/** application earnings of a month are released on the 15th (configurable) of the following month */
function consultant_application_release(string $paidAt): string
{
    $day = (int) (cfg('consultant.application_payday') ?? 15);
    return date('Y-m-', strtotime('first day of next month', strtotime($paidAt))) . str_pad((string) $day, 2, '0', STR_PAD_LEFT);
}

/**
 * Everything a consultant has earned: one line per payout, totals, and progress towards the sponsored trip.
 *   application: the referred student paid the application fee → ₹1,000, released on the 15th of the next month
 *   admission:   the referred student paid the registration fee (admission confirmed) → by programme + round,
 *                released within 30 days of the student's full payment
 */
function consultant_earnings(int $influencerId): array
{
    $c = cfg('consultant');
    $st = db()->prepare('SELECT * FROM applicants WHERE influencer_id = ? ORDER BY created_at');
    $st->execute([$influencerId]);
    $lines = [];
    $byStudent = [];
    $apps = 0; $adms = 0; $appTotal = 0; $admTotal = 0; $potential = 0;
    foreach ($st->fetchAll() as $r) {
        $d = app_data($r);
        $prog = ($d['details']['program'] ?? '') ?: $r['program'];
        $sid = (int) $r['id'];
        $byStudent[$sid] = 0;
        if (!empty($d['fee']['paid'])) {
            $apps++;
            $amt = (int) $c['per_application'];
            $appTotal += $amt;
            $byStudent[$sid] += $amt;
            $at = (string) ($d['fee']['at'] ?? $r['created_at']);
            $lines[] = ['type' => 'application', 'student' => $r['name'], 'program' => $prog, 'amount' => $amt, 'at' => $at, 'release' => consultant_application_release($at)];
        }
        if (!empty($d['registration']['paid'])) {
            $adms++;
            $round = (int) ($d['registration']['round'] ?? 1);
            $amt = consultant_admission_payout($prog, $round);
            $admTotal += $amt;
            $byStudent[$sid] += $amt;
            $at = (string) ($d['registration']['at'] ?? 'now');
            $lines[] = ['type' => 'admission', 'student' => $r['name'], 'program' => $prog, 'round' => $round, 'amount' => $amt, 'at' => $at,
                'release' => date('Y-m-d', strtotime($at) + (int) $c['admission_days'] * 86400)];
        } elseif (offer_accepted($d)) {
            $potential += consultant_admission_payout($prog, current_admission_round()); // offer made, admission not confirmed yet
        }
    }
    usort($lines, fn($a, $b) => strcmp($b['at'], $a['at']));
    $today = date('Y-m-d');
    $upcoming = array_sum(array_map(fn($l) => $l['release'] >= $today ? $l['amount'] : 0, $lines));
    // next application payday: the 15th of this month if it hasn't passed yet, otherwise the 15th of next month
    $thisPayday = date('Y-m-') . str_pad((string) $c['application_payday'], 2, '0', STR_PAD_LEFT);
    $nextApp = $today <= $thisPayday ? $thisPayday : consultant_application_release($today);
    $nextAppAmount = array_sum(array_map(fn($l) => $l['type'] === 'application' && $l['release'] === $nextApp ? $l['amount'] : 0, $lines));
    $t = $c['trip'];
    return [
        'lines' => $lines, 'by_student' => $byStudent,
        'applications' => $apps, 'admissions' => $adms,
        'application_total' => $appTotal, 'admission_total' => $admTotal, 'total' => $appTotal + $admTotal,
        'upcoming' => $upcoming, 'potential' => $potential,
        'next_application_date' => $nextApp, 'next_application_amount' => $nextAppAmount,
        'trip' => $t + [
            'app_pct' => min(100, (int) floor($apps / max(1, $t['applications']) * 100)),
            'adm_pct' => min(100, (int) floor($adms / max(1, $t['admissions']) * 100)),
            'won' => $apps >= $t['applications'] && $adms >= $t['admissions'],
        ],
    ];
}

/* ---------------- money paid to consultants (entered by hand in the admin panel) ---------------- */

const CONSULTANT_PAY_METHODS = ['Bank transfer', 'UPI', 'Cheque', 'Cash', 'Other'];

/** every payment recorded for a consultant, newest first */
function consultant_payments(int $influencerId): array
{
    $st = db()->prepare('SELECT * FROM consultant_payments WHERE influencer_id = ? ORDER BY paid_on DESC, id DESC');
    $st->execute([$influencerId]);
    return $st->fetchAll();
}

/** ₹ paid so far to one consultant */
function consultant_paid_total(int $influencerId): int
{
    $st = db()->prepare('SELECT COALESCE(SUM(amount), 0) FROM consultant_payments WHERE influencer_id = ?');
    $st->execute([$influencerId]);
    return (int) $st->fetchColumn();
}

/** ₹ paid so far to every consultant: [influencer_id => total] */
function consultant_paid_totals(): array
{
    return array_map('intval', db()->query('SELECT influencer_id, SUM(amount) FROM consultant_payments GROUP BY influencer_id')->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** read + check the payment form; returns [fields, error message or null] */
function consultant_payment_input(array $in): array
{
    $amount = (int) preg_replace('/\D/', '', explode('.', (string) ($in['amount'] ?? ''))[0]);
    $date = (string) ($in['paid_on'] ?? '');
    $method = in_array($in['method'] ?? '', CONSULTANT_PAY_METHODS, true) ? (string) $in['method'] : '';
    $f = ['amount' => $amount, 'paid_on' => $date, 'method' => $method,
        'reference' => clean_str($in['reference'] ?? '', 100), 'note' => clean_str($in['note'] ?? '', 255)];
    $d = DateTime::createFromFormat('!Y-m-d', $date);
    if ($amount < 1 || $amount > 10000000) return [$f, 'Please enter the amount paid in whole rupees.'];
    if (!$d || $d->format('Y-m-d') !== $date || $date > date('Y-m-d')) return [$f, 'Please enter a valid payment date (not in the future).'];
    return [$f, null];
}

/** ₹ amount in Indian digit grouping: 115000 → ₹1,15,000 */
function inr(int|float $n): string
{
    $neg = $n < 0;
    $s = (string) (int) round(abs($n));
    if (strlen($s) > 3) {
        $last3 = substr($s, -3);
        $rest = substr($s, 0, -3);
        $s = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest) . ',' . $last3;
    }
    return ($neg ? '-' : '') . '₹' . $s;
}
