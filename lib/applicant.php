<?php
/*
 * Applicants: loading, progress, CBCAT paper/scoring, and the view sent to the browser.
 */
declare(strict_types=1);

const STEP_IDS = ['details', 'fee', 'profiling', 'video', 'cbcat', 'interview', 'result', 'registration'];
const STEP_TITLES = [
    'details' => 'Student Details', 'fee' => 'Application Fee', 'profiling' => 'Profiling Form', 'video' => 'Video Essay',
    'cbcat' => 'CBCAT (Test)', 'interview' => 'Interview', 'result' => 'Admission Result', 'registration' => 'Registration Fee',
];
define('STEP_COUNT', count(STEP_IDS));

/** the registration fee step exists only for students who were offered a seat */
function offer_accepted(array $d): bool { return (($d['result']['decision'] ?? '') === 'accepted'); }

/** a published result that is not an offer ends the journey at the result step */
function journey_closed(array $d): bool { return !empty($d['result']['decision']) && !offer_accepted($d); }

/** ₹ amount for an online payment purpose: 'fee' (application) or 'registration' */
function fee_amount(string $purpose): int { return (int) cfg($purpose === 'registration' ? 'reg_fee' : 'app_fee'); }

/** the discounts (₹ off the application fee) a consultant can choose for their referral code — one at a time */
const REFERRAL_DISCOUNTS = [250, 500, 1000];

/**
 * What this student pays for the application fee. A student linked to a consultant (through their link or by
 * entering the referral code) gets the discount that consultant has chosen — read live, so a change by the
 * consultant applies to every student who has not paid yet. Only the application fee is ever discounted.
 * Returns ['list' => 2500, 'discount' => 500, 'due' => 2000, 'code' => 'PRIYA27' | null].
 */
function app_fee_quote(array $row): array
{
    $list = fee_amount('fee');
    $q = ['list' => $list, 'discount' => 0, 'due' => $list, 'code' => null];
    if (empty($row['influencer_id'])) return $q;
    $st = db()->prepare('SELECT code, discount FROM influencers WHERE id = ? AND active = 1');
    $st->execute([(int) $row['influencer_id']]);
    $inf = $st->fetch();
    if (!$inf) return $q;
    $q['code'] = $inf['code'];
    $disc = in_array((int) $inf['discount'], REFERRAL_DISCOUNTS, true) ? (int) $inf['discount'] : 0;
    $disc = min($disc, max(0, $list - 1)); // never free (e.g. while app_fee is ₹1 for gateway testing)
    $q['discount'] = $disc;
    $q['due'] = $list - $disc;
    return $q;
}

/** ₹ the student pays for a purpose, after any referral discount (application fee only) */
function fee_due(array $row, string $purpose): int { return $purpose === 'fee' ? app_fee_quote($row)['due'] : fee_amount($purpose); }

/**
 * The lowest amount we accept as the application fee for a returning payment: the amount the order was created for
 * (the consultant may have changed the discount since) or today's price, whichever is lower — never below the
 * smallest price any referral code can give.
 */
function fee_min_accepted(array $row, ?float $orderAmount): float
{
    $floor = (float) max(1, fee_amount('fee') - max(REFERRAL_DISCOUNTS));
    $due = (float) fee_due($row, 'fee');
    return max($floor, $orderAmount !== null && $orderAmount > 0 ? min($due, $orderAmount) : $due);
}

/** extra fields saved with a paid application fee when a referral discount was given: list price, discount, code */
function fee_discount_fields(array $row, float $paid): array
{
    $list = fee_amount('fee');
    if ($paid + 0.001 >= $list) return [];
    return ['list' => $list, 'discount' => (int) round($list - $paid), 'coupon' => (string) ($row['referral_code'] ?? '')];
}


/* ---------------- CBCAT: one unique paper per student, scored on the server ---------------- */
require_once __DIR__ . '/cbcat_bank.php';

/** B.Sc Nursing and BPT take the PCB track; GNM takes the Open GNM track */
function cbcat_track(string $program): string { return $program === 'gnm' ? 'gnm' : 'pcb'; }

function cbcat_shuffle(array $a): array
{
    for ($i = count($a) - 1; $i > 0; $i--) {
        $j = random_int(0, $i); // cryptographically random, so papers can't be predicted
        [$a[$i], $a[$j]] = [$a[$j], $a[$i]];
    }
    return $a;
}

/**
 * Sections A–E (everyone) + section F for the student's track. Questions are shuffled only inside their own
 * section (a reasoning question never moves to another section) and every question's options are shuffled.
 * Item: ['id' => bank id, 'p' => [bank option index shown as A, as B, as C, as D]]
 */
function cbcat_build_paper(string $program): array
{
    $track = cbcat_track($program);
    $paper = [];
    foreach (array_keys(CBCAT_SECTIONS) as $s) {
        $ids = array_keys(array_filter(CBCAT_BANK, fn($q) => $q['s'] === $s && ($s !== 'F' || $q['t'] === $track)));
        foreach (cbcat_shuffle($ids) as $id) $paper[] = ['id' => $id, 'p' => cbcat_shuffle([0, 1, 2, 3])];
    }
    return $paper;
}

function cbcat_section_name(string $s, ?string $track = null): string
{
    return $s === 'F' ? 'Section F – ' . (CBCAT_TRACK_NAMES[$track ?? 'pcb'] ?? 'Programme track') : 'Section ' . $s . ' – ' . CBCAT_SECTIONS[$s]['name'];
}

/** what the student's screen gets: questions + options in their own order, with section headings — no answers */
function cbcat_public_paper(array $paper): array
{
    return array_map(function ($it) {
        $q = CBCAT_BANK[$it['id']] ?? null;
        if (!$q) return ['s' => '?', 'q' => 'Question unavailable', 'o' => ['—', '—', '—', '—']];
        return ['s' => $q['s'], 'q' => $q['q'], 'o' => array_map(fn($k) => $q['o'][$k], $it['p'])];
    }, $paper);
}

function cbcat_sections_meta(array $paper, ?string $track): array
{
    $out = [];
    foreach ($paper as $i => $it) {
        $s = CBCAT_BANK[$it['id']]['s'] ?? '?';
        if (!isset($out[$s])) $out[$s] = ['key' => $s, 'name' => cbcat_section_name($s, $track), 'from' => $i, 'count' => 0];
        $out[$s]['count']++;
    }
    return array_values($out);
}

/** is the displayed option the student picked the correct one? */
function cbcat_is_correct(array $item, $choice): bool
{
    $q = CBCAT_BANK[$item['id']] ?? null;
    return $q !== null && $choice !== null && isset($item['p'][(int) $choice]) && $item['p'][(int) $choice] === $q['a'];
}

/** total + per-section score (only ever shown to admins, and to the student after the result is published) */
function cbcat_score_paper(array $paper, array $answers): array
{
    $sections = [];
    $correct = 0;
    foreach ($paper as $i => $it) {
        $s = CBCAT_BANK[$it['id']]['s'] ?? '?';
        $sections[$s] ??= ['correct' => 0, 'total' => 0, 'answered' => 0];
        $sections[$s]['total']++;
        $ans = $answers[(string) $i] ?? $answers[$i] ?? null;
        if ($ans !== null) $sections[$s]['answered']++;
        if (cbcat_is_correct($it, $ans)) { $sections[$s]['correct']++; $correct++; }
    }
    return ['correct' => $correct, 'total' => count($paper), 'sections' => $sections];
}

/** turn a running test into its final record (completed or disqualified) */
function cbcat_finish(array $c, string $status, bool $auto = false): array
{
    $paper = $c['session']['paper'] ?? [];
    $answers = (array) ($c['session']['answers'] ?? []);
    $sc = cbcat_score_paper($paper, $answers);
    return [
        'status' => $status, 'attempt' => (int) ($c['attempt'] ?? 1), 'track' => $c['track'] ?? null, 'startedAt' => $c['startedAt'] ?? null,
        'answered' => count($answers), 'total' => $sc['total'], 'score' => $sc['correct'], 'sections' => $sc['sections'],
        'paper' => $paper, 'answers' => $answers, 'at' => date('c'), 'auto' => $auto,
    ];
}

function cbcat_total_for(string $program): int
{
    $track = cbcat_track($program);
    return count(array_filter(CBCAT_BANK, fn($q) => $q['s'] !== 'F' || $q['t'] === $track));
}

function applicant_by_id(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM applicants WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function applicant_by_phone(string $phone): ?array
{
    $st = db()->prepare('SELECT * FROM applicants WHERE phone = ?');
    $st->execute([$phone]);
    return $st->fetch() ?: null;
}

function app_data(array $row): array
{
    $out = [];
    foreach (STEP_IDS as $s) $out[$s] = jdecode($row[$s]);
    return $out;
}

function step_done(string $id, array $d): bool
{
    switch ($id) {
        case 'details':   return !empty($d['details']['submitted']);
        case 'fee':       return !empty($d['fee']['paid']);
        case 'profiling': return !empty($d['profiling']['submitted']);
        case 'video':     return !empty($d['video']['submitted']);
        case 'cbcat':     return in_array($d['cbcat']['status'] ?? null, ['completed', 'exempt'], true);
        case 'interview': return ($d['interview']['status'] ?? null) === 'completed';
        case 'result':    return !empty($d['result']['decision']);
        case 'registration': return !empty($d['registration']['paid']);
    }
    return false;
}

/** first step that is not finished (the one the student is on) */
function current_step(array $d): string
{
    foreach (STEP_IDS as $s) {
        if ($s === 'registration' && journey_closed($d)) return 'result';
        if (!step_done($s, $d)) return $s;
    }
    return 'registration';
}

function step_unlocked(string $id, array $d): bool
{
    return array_search($id, STEP_IDS, true) <= array_search(current_step($d), STEP_IDS, true);
}

/** save one step's JSON and refresh the progress columns used by the admin panel */
/** the admission round admissions are currently in (1–6), set by admins in Settings; decides the consultant payout */
function current_admission_round(): int
{
    $r = (int) setting_get('admission_round', '1');
    return $r >= 1 && $r <= 6 ? $r : 1;
}

function save_step(int $id, string $step, ?array $value): array
{
    if (!in_array($step, STEP_IDS, true)) throw new InvalidArgumentException('bad step');
    // a confirmed admission remembers the round it happened in (online, demo or marked by an admin)
    if ($step === 'registration' && !empty($value['paid']) && empty($value['round'])) $value['round'] = current_admission_round();
    db()->prepare("UPDATE applicants SET `$step` = ? WHERE id = ?")->execute([jencode($value), $id]);
    $row = applicant_by_id($id);
    $d = app_data($row);
    $done = 0;
    foreach (STEP_IDS as $s) if (step_done($s, $d)) $done++;
    $stage = current_step($d);
    if ($stage === 'cbcat' && ($d['cbcat']['status'] ?? '') === 'disqualified') $stage = 'disqualified';
    if (journey_closed($d) || $done === STEP_COUNT) $stage = 'done';
    db()->prepare('UPDATE applicants SET steps_done = ?, stage = ? WHERE id = ?')->execute([$done, $stage, $id]);
    $row['steps_done'] = $done;
    $row['stage'] = $stage;
    return $row;
}

function cbcat_violations(int $applicantId, int $attempt): array
{
    $st = db()->prepare('SELECT id, type, message, snapshot, created_at FROM cbcat_violations WHERE applicant_id = ? AND attempt = ? ORDER BY id');
    $st->execute([$applicantId, $attempt]);
    return $st->fetchAll();
}

/** a test whose time ran out while the page was closed is submitted automatically */
function cbcat_finalize_if_expired(array $row): array
{
    $c = jdecode($row['cbcat']);
    if (($c['status'] ?? '') !== 'in_test' || empty($c['session']['endsAt'])) return $row;
    if ((int) $c['session']['endsAt'] / 1000 + 60 > time()) return $row;
    $c = cbcat_finish($c, 'completed', true);
    log_activity((int) $row['id'], 'cbcat_auto_submit', "Time ran out — submitted automatically (answered {$c['answered']}/{$c['total']})");
    return save_step((int) $row['id'], 'cbcat', $c);
}

/** everything the student's page needs — no answer key, no internal fields */
function client_view(array $row): array
{
    $d = app_data($row);
    $base = 'api/app.php?action=snapshot&id=';
    $mapV = fn($v) => ['type' => $v['type'], 'message' => $v['message'], 'at' => iso($v['created_at']), 'snap' => $v['snapshot'] ? $base . $v['id'] : null];

    if ($d['cbcat']) {
        $c = $d['cbcat'];
        $attempt = (int) ($c['attempt'] ?? 1);
        $viol = array_map($mapV, cbcat_violations((int) $row['id'], $attempt));

        if (($c['status'] ?? '') === 'in_test') {
            $paper = $c['session']['paper'] ?? [];
            $c['questions'] = cbcat_public_paper($paper);
            $c['sections'] = cbcat_sections_meta($paper, $c['track'] ?? null);
            $c['session']['violations'] = $viol;
            unset($c['session']['paper']); // ids + option order stay on the server
        } elseif (in_array($c['status'] ?? '', ['completed', 'disqualified'], true)) {
            $c['violations'] = $viol;
            // CBCAT marks are never sent to the student — admins only
        }
        unset($c['answers'], $c['paper'], $c['score']);
        if (($c['status'] ?? '') !== 'in_test') unset($c['sections']); // after the test 'sections' = per-section marks (admin only)
        $d['cbcat'] = $c;
    }
    if ($d['video']) unset($d['video']['file']);
    // internal admin fields never go to the student
    if ($d['interview']) unset($d['interview']['notes'], $d['interview']['rating'], $d['interview']['by'], $d['interview']['link_manual']);
    if ($d['result']) unset($d['result']['note'], $d['result']['by']);
    if ($d['fee']) unset($d['fee']['by']);
    if ($d['registration']) unset($d['registration']['by'], $d['registration']['atom_token']);
    if ($d['fee']) unset($d['fee']['atom_token']);
    if (!empty($d['interview']['link']) && !preg_match('#^https?://#i', $d['interview']['link'])) unset($d['interview']['link']);

    return [
        'profile' => [
            'name' => $row['name'], 'email' => $row['email'], 'phone' => $row['phone'],
            'program' => $row['program'], 'createdAt' => iso($row['created_at']),
        ],
        'data' => $d,
        // application fee after any referral discount
        'feeQuote' => (function () use ($row) {
            $q = app_fee_quote($row);
            return ['list' => $q['list'], 'discount' => $q['discount'], 'due' => $q['due'], 'code' => $q['code'],
                'linked' => !empty($row['influencer_id'])];
        })(),
    ];
}

function public_config(): array
{
    return [
        'demo' => is_local(),
        'paymentMode' => cfg('payment_mode') === 'razorpay' ? (function_exists('rzp_enabled') && rzp_enabled() ? 'razorpay' : 'manual')
            : (cfg('payment_mode') === 'atom' ? (function_exists('atom_enabled') && atom_enabled() ? 'atom' : 'manual') : cfg('payment_mode')),
        'paymentTest' => (function_exists('rzp_test_mode') && cfg('payment_mode') === 'razorpay' && rzp_test_mode()) || (cfg('payment_mode') === 'atom' && function_exists('atom_is_uat') && atom_is_uat()),
        'paymentSmallFee' => (int) cfg('app_fee') < 2500,
        'fee' => cfg('app_fee'),
        'regFee' => cfg('reg_fee'),
        'exemptPct' => cfg('cbcat_exempt_pct'),
        'cbcatMinutes' => cfg('cbcat_minutes'),
        'cbcatTotal' => 100, // 70 common (A–E) + 30 programme track (F)
        'maxWarnings' => cfg('max_warnings'),
        'videoMaxMb' => cfg('video_max_mb'),
        'whatsapp' => exotel_configured(),
    ];
}

/* ---------------- interview slots (one student per slot) ---------------- */

/** every bookable slot: ['Y-m-d' => [timestamp, ...]] for the configured week, 10:00–16:00 */
function interview_slot_grid(): array
{
    $c = cfg('interview');
    [$sh, $sm] = array_map('intval', explode(':', $c['start']));
    [$eh, $em] = array_map('intval', explode(':', $c['end']));
    $grid = [];
    for ($d = 0; $d <= (int) $c['days']; $d++) { // one extra day: if today's slots are over, the week still has 7 days
        $day = strtotime("today +$d day");
        $from = $day + $sh * 3600 + $sm * 60;
        $last = $day + $eh * 3600 + $em * 60 - $c['step'] * 60; // the last interview must finish by the end time
        for ($t = $from; $t <= $last; $t += $c['step'] * 60) $grid[date('Y-m-d', $day)][] = $t;
    }
    return $grid;
}

function interview_slot_bookable(int $ts): bool
{
    if ($ts < time() + cfg('interview.min_notice_minutes') * 60) return false;
    foreach (interview_slot_grid() as $times) if (in_array($ts, $times, true)) return true;
    return false;
}

/** slot_at timestamp => applicant_id, for every booked slot from now on */
function interview_taken_slots(): array
{
    $out = [];
    foreach (db()->query('SELECT slot_at, applicant_id FROM interview_slots WHERE slot_at >= CURDATE()')->fetchAll() as $r) {
        $out[strtotime($r['slot_at'])] = (int) $r['applicant_id'];
    }
    return $out;
}

/**
 * Give $ts to this applicant (their previous slot is released). Returns false if someone else already has it.
 * The slot's primary key makes double-booking impossible even if two students click at the same moment.
 */
function interview_lock_slot(int $applicantId, int $ts, string $by = 'student'): bool
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM interview_slots WHERE applicant_id = ?')->execute([$applicantId]);
        $pdo->prepare('INSERT INTO interview_slots (slot_at, applicant_id, booked_by) VALUES (?, ?, ?)')->execute([date('Y-m-d H:i:s', $ts), $applicantId, $by]);
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') return false; // slot already taken
        throw $e;
    }
}

function interview_release_slot(int $applicantId): void
{
    db()->prepare('DELETE FROM interview_slots WHERE applicant_id = ?')->execute([$applicantId]);
}

/* ---------------- step tracking (admin + partner panels) ---------------- */

/**
 * The 7 steps for one applicant with when each was completed:
 * [['id','title','n','done','current','at' (Y-m-d H:i:s or null),'note'], ...]
 */
function step_timeline(array $row): array
{
    $d = app_data($row);
    $c = $d['cbcat'] ?? [];
    $iv = $d['interview'] ?? [];
    $res = $d['result'] ?? [];
    $toDt = fn($v) => $v ? date('Y-m-d H:i:s', strtotime((string) $v)) : null;
    $at = [
        'details'   => $toDt($d['details']['at'] ?? null),
        'fee'       => $toDt($d['fee']['at'] ?? null),
        'profiling' => $toDt($d['profiling']['at'] ?? null),
        'video'     => $toDt($d['video']['at'] ?? null),
        'cbcat'     => $toDt($c['at'] ?? null),
        'interview' => $toDt(($iv['status'] ?? '') === 'completed' ? ($iv['at'] ?? $iv['slot'] ?? null) : null),
        'result'    => $toDt($res['at'] ?? null),
        'registration' => $toDt($d['registration']['at'] ?? null),
    ];
    $note = [
        'fee'       => !empty($d['fee']['paid']) ? '₹' . number_format((float) ($d['fee']['amount'] ?? 0)) . (!empty($d['fee']['method']) ? ' · ' . $d['fee']['method'] : '') : '',
        'cbcat'     => match ($c['status'] ?? '') {
            'completed' => 'Score ' . ($c['score'] ?? '?') . '/' . ($c['total'] ?? 100),
            'exempt' => 'Exempt', 'in_test' => 'Taking the test now', 'disqualified' => 'Disqualified', default => '',
        },
        'interview' => match ($iv['status'] ?? '') {
            'scheduled' => 'Booked for ' . date('d M, g:i A', strtotime((string) $iv['slot'])),
            'completed' => 'Interviewed' . (!empty($iv['rating']) ? ' · rated ' . $iv['rating'] . '/5' : ''), default => '',
        },
        'result'    => ['accepted' => 'Accepted', 'waitlist' => 'Waitlisted', 'rejected' => 'Not selected'][$res['decision'] ?? ''] ?? '',
        'registration' => !empty($d['registration']['paid']) ? '₹' . number_format((float) ($d['registration']['amount'] ?? 0)) . (!empty($d['registration']['method']) ? ' · ' . $d['registration']['method'] : '')
            : (journey_closed($d) ? 'Not applicable (no offer)' : ''),
    ];
    $cur = current_step($d);
    $out = [];
    foreach (STEP_IDS as $i => $s) {
        $done = step_done($s, $d);
        $out[] = ['id' => $s, 'title' => STEP_TITLES[$s], 'n' => $i + 1, 'done' => $done, 'current' => !$done && $cur === $s, 'na' => $s === 'registration' && journey_closed($d),
            'at' => $done ? $at[$s] : null, 'note' => $note[$s] ?? '', 'blocked' => $s === 'cbcat' && ($c['status'] ?? '') === 'disqualified'];
    }
    return $out;
}

/** when the applicant last completed a step (or signed up) */
function last_step_at(array $row): string
{
    $last = $row['created_at'];
    foreach (step_timeline($row) as $s) if ($s['at'] && $s['at'] > $last) $last = $s['at'];
    return $last;
}

/* ---------------- settings (admin-editable, stored in the settings table) ---------------- */

function setting_get(string $k, string $default = ''): string
{
    $st = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? $default : (string) $v;
}

function setting_set(string $k, string $v): void
{
    db()->prepare('REPLACE INTO settings (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

