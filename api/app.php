<?php
/*
 * Student API for application.php.   POST api/app.php?action=…   (JSON in / JSON out)
 * Every call must carry the header  X-CBC-Request: 1  (stops other websites from posting here).
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/otp.php';
require __DIR__ . '/../lib/crm.php';
require __DIR__ . '/../lib/applicant.php';
require __DIR__ . '/../lib/mailer.php';
require __DIR__ . '/../lib/referral.php';
require __DIR__ . '/../lib/payment.php';
require __DIR__ . '/../lib/atom.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'");
header('Cache-Control: no-store');

/** send the JSON reply and close the connection, then keep running $after (slow work like email) */
function respond_then(array $body, callable $after): void
{
    $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    ignore_user_abort(true);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    while (ob_get_level() > 0) ob_end_clean();
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Encoding: none');
    header('Content-Length: ' . strlen($json));
    header('Connection: close');
    echo $json;
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    try { $after(); } catch (Throwable $e) { app_log('after-response task failed', ['error' => $e->getMessage()]); }
    exit;
}

function out(array $body, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(string $msg, int $code = 400, array $extra = []): void { out(['ok' => false, 'error' => $msg] + $extra, $code); }

function input(): array
{
    static $in = null;
    if ($in === null) {
        if (str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 1048576) fail('Request payload too large', 413);
            $raw = file_get_contents('php://input', false, null, 0, 1048577) ?: '';
            if (strlen($raw) > 1048576) fail('Request payload too large', 413);
            $in = json_decode($raw, true) ?: [];
        } else {
            $in = $_POST;
        }
        if (!is_array($in)) $in = [];
    }
    return $in;
}

function me_or_401(): array
{
    $id = (int) ($_SESSION['applicant_id'] ?? 0);
    $row = $id ? applicant_by_id($id) : null;
    // the login must belong to this exact applicant (an id alone could be reused after records are deleted)
    if ($row && !hash_equals((string) ($_SESSION['applicant_phone'] ?? ''), $row['phone'])) $row = null;
    if (!$row) { unset($_SESSION['applicant_id'], $_SESSION['applicant_phone']); fail('Please log in again.', 401); }
    return cbcat_finalize_if_expired($row);
}

/** null when the password is acceptable, otherwise the reason */
function password_problem(string $p): ?string
{
    if (strlen($p) < 8) return 'Password must be at least 8 characters.';
    if (strlen($p) > 72) return 'Password is too long (max 72 characters).';
    if (!preg_match('/[A-Za-z]/', $p) || !preg_match('/[0-9]/', $p)) return 'Password must contain at least one letter and one number.';
    return null;
}

function user_out(array $row, array $extra = []): void
{
    out(['ok' => true, 'user' => client_view($row)] + $extra);
}

function require_step(array $row, string $step): array
{
    $d = app_data($row);
    if (!step_unlocked($step, $d)) fail('Please complete the earlier steps first.', 409);
    return $d;
}

try {
    $action = (string) ($_GET['action'] ?? '');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    // same-site checks
    if ($method !== 'GET' || $action !== 'snapshot') {
        if (($_SERVER['HTTP_X_CBC_REQUEST'] ?? '') !== '1') fail('Bad request', 400);
        $host = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) !== $host) fail('Forbidden', 403);
    }
    $readOnly = ['me', 'config', 'snapshot', 'interview_slots'];
    if (!in_array($action, $readOnly, true) && $method !== 'POST') fail('Method not allowed', 405);

    start_session();
    if (!rate_limit('ip:' . client_ip(), 600, 600)) fail('Too many requests. Please slow down.', 429);

    switch ($action) {

        /* ------------------------------------------------ public */
        case 'config':
            out(['ok' => true, 'config' => public_config()]);

        case 'me':
            if (empty($_SESSION['applicant_id'])) out(['ok' => true, 'user' => null, 'config' => public_config()]);
            $row = me_or_401();
            crm_retry_pending();
            out(['ok' => true, 'user' => client_view($row), 'config' => public_config()]);

        /*
         * Sign-up:   otp_send(mode=signup, details + password) → WhatsApp OTP → otp_verify → account created
         * Login:     login(phone, password)
         * Forgot:    otp_send(mode=reset) → WhatsApp OTP → otp_verify(mode=reset, new password) → logged in
         */
        case 'otp_send': {
            $in = input();
            $mode = $in['mode'] ?? '';
            $phone = preg_replace('/\D/', '', (string) ($in['phone'] ?? '')) ?? '';
            if (!in_array($mode, ['signup', 'reset'], true)) fail('Bad request');
            if (!valid_mobile($phone)) fail('Please enter a valid 10-digit Indian mobile number.', 422);
            if (!rate_limit('otp-ip:' . client_ip(), 20, 3600)) fail('Too many attempts from this network. Please try again later.', 429);

            $exists = applicant_by_phone($phone);
            if ($mode === 'signup') {
                if (!empty($in['website'])) out(['ok' => true, 'channel' => 'whatsapp', 'resendIn' => 30]); // bot trap
                if ($exists) fail('This number already has an application. Please log in instead.', 409, ['code' => 'exists']);
                $name = clean_str($in['name'] ?? '', 100);
                $email = strtolower(clean_str($in['email'] ?? '', 150));
                $program = (string) ($in['program'] ?? '');
                $password = (string) ($in['password'] ?? '');
                if (mb_strlen($name) < 2) fail('Please enter your full name.', 422);
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.', 422);
                if (!isset(cfg('programs')[$program])) fail('Please choose a programme.', 422);
                if ($err = password_problem($password)) fail($err, 422);
                if (empty($in['consent'])) fail('Please accept the contact consent to continue.', 422);
                $_SESSION['pending_signup'] = ['phone' => $phone, 'name' => $name, 'email' => $email, 'program' => $program,
                    'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'at' => time()];
            } elseif (!$exists) {
                fail('No application found for this number. Please sign up first.', 404, ['code' => 'missing']);
            }

            $r = otp_issue($phone, $mode);
            if (!$r['ok']) fail($r['error'], $r['http'] ?? 429, isset($r['wait']) ? ['wait' => $r['wait']] : []);
            out(['ok' => true, 'channel' => $r['channel'], 'resendIn' => $r['resendIn']] + ($r['code'] ? ['demoOtp' => $r['code']] : []));
        }

        case 'otp_verify': {
            $in = input();
            $mode = $in['mode'] ?? 'signup';
            $phone = preg_replace('/\D/', '', (string) ($in['phone'] ?? '')) ?? '';
            $code = preg_replace('/\D/', '', (string) ($in['code'] ?? '')) ?? '';
            if (!valid_mobile($phone) || !in_array($mode, ['signup', 'reset'], true)) fail('Bad request');
            if ($mode === 'reset' && ($err = password_problem((string) ($in['password'] ?? '')))) fail($err, 422);
            if (!rate_limit('verify:' . $phone, 15, 900)) fail('Too many attempts. Please wait a few minutes.', 429);

            $chk = otp_check($phone, $code, $mode);
            if (!$chk['ok']) fail($chk['error'], 422);

            $row = applicant_by_phone($phone);
            $isNew = false;
            if ($mode === 'signup') {
                if (!$row) {
                    $p = $_SESSION['pending_signup'] ?? null;
                    if (!$p || $p['phone'] !== $phone || time() - $p['at'] > 3600) fail('Your sign-up session expired. Please fill in the form again.', 410);
                    try {
                        db()->prepare('INSERT INTO applicants (phone, name, email, password_hash, program, signup_ip) VALUES (?, ?, ?, ?, ?, ?)')
                            ->execute([$phone, $p['name'], $p['email'], $p['password_hash'], $p['program'], client_ip()]);
                        $isNew = true;
                    } catch (PDOException $e) {
                        if ($e->getCode() !== '23000') throw $e; // signed up twice in parallel
                    }
                    $row = applicant_by_phone($phone);
                    unset($_SESSION['pending_signup']);
                }
            } else {
                if (!$row) fail('No application found for this number.', 404);
                db()->prepare('UPDATE applicants SET password_hash = ? WHERE id = ?')->execute([password_hash((string) $in['password'], PASSWORD_DEFAULT), $row['id']]);
                log_activity((int) $row['id'], 'password_reset', 'via WhatsApp OTP');
            }
            session_regenerate_id(true);
            $_SESSION['applicant_id'] = (int) $row['id'];
            $_SESSION['applicant_phone'] = $row['phone'];
            db()->prepare('UPDATE applicants SET last_login_at = NOW() WHERE id = ?')->execute([$row['id']]);
            log_activity((int) $row['id'], $isNew ? 'signup' : 'login', $isNew ? 'Account created (mobile verified on WhatsApp)' : 'Logged in after password reset');
            if ($isNew) {
                referral_attach((int) $row['id']); // influencer link remembered in this browser → credited for good
                crm_queue(applicant_by_id((int) $row['id']), 'signup');
            }
            user_out(cbcat_finalize_if_expired(applicant_by_id((int) $row['id'])), ['isNew' => $isNew]);
        }

        case 'login': {
            $in = input();
            $phone = preg_replace('/\D/', '', (string) ($in['phone'] ?? '')) ?? '';
            $password = (string) ($in['password'] ?? '');
            if (!valid_mobile($phone)) fail('Please enter a valid 10-digit mobile number.', 422);
            if ($password === '') fail('Please enter your password.', 422);
            if (!rate_limit('login:' . $phone, 8, 900) || !rate_limit('login-ip:' . client_ip(), 40, 900)) {
                fail('Too many login attempts. Please wait 15 minutes or reset your password.', 429);
            }
            $row = applicant_by_phone($phone);
            if ($row && empty($row['password_hash'])) {
                fail('Please set a password first using “Forgot password?”.', 409, ['code' => 'no_password']);
            }
            if (!$row || !password_verify($password, $row['password_hash'])) {
                if ($row) log_activity((int) $row['id'], 'login_failed', 'Wrong password');
                fail('Wrong mobile number or password.', 422, ['code' => 'bad_login']);
            }
            db()->prepare('DELETE FROM rate_limits WHERE k = ?')->execute(['login:' . $phone]); // only wrong passwords count towards the lockout
            if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE applicants SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $row['id']]);
            }
            session_regenerate_id(true);
            $_SESSION['applicant_id'] = (int) $row['id'];
            $_SESSION['applicant_phone'] = $row['phone'];
            db()->prepare('UPDATE applicants SET last_login_at = NOW() WHERE id = ?')->execute([$row['id']]);
            log_activity((int) $row['id'], 'login', 'Logged in with password');
            user_out(cbcat_finalize_if_expired(applicant_by_id((int) $row['id'])));
        }

        case 'logout':
            if (!empty($_SESSION['applicant_id'])) log_activity((int) $_SESSION['applicant_id'], 'logout');
            unset($_SESSION['applicant_id'], $_SESSION['applicant_phone'], $_SESSION['pending_signup']);
            session_regenerate_id(true);
            out(['ok' => true]);

        /* ------------------------------------------------ 1. details */
        case 'save_details': {
            $row = me_or_401();
            $d = app_data($row);
            if (!empty($d['fee']['paid'])) fail('Your details are locked after payment. Please contact admissions to change them.', 409);
            $in = input();
            $f = is_array($in['fields'] ?? null) ? $in['fields'] : [];
            $draft = !empty($in['draft']);
            $v = [];
            $text = ['name' => 100, 'dob' => 10, 'gender' => 30, 'email' => 150, 'city' => 60, 'state' => 60, 'district' => 60,
                'parentName' => 100, 'parentRelation' => 20, 'parentPhone' => 10, 'parentEmail' => 150, 'school' => 150,
                'board' => 40, 'stream' => 60, 'year12' => 30, 'pct12' => 6, 'pct10' => 6, 'program' => 10];
            foreach ($text as $k => $max) $v[$k] = clean_str($f[$k] ?? '', $max);
            $v['email'] = strtolower($v['email']);
            $v['parentEmail'] = strtolower($v['parentEmail']);

            if (!$draft) {
                $missing = array_keys(array_filter($v, fn($x, $k) => $x === '' && $k !== 'parentEmail', ARRAY_FILTER_USE_BOTH));
                if ($missing) fail('Please fill in all required fields.', 422, ['fields' => $missing]);
                if (!isset(cfg('programs')[$v['program']])) fail('Please choose a programme.', 422);
                if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) fail('Please enter a valid email address.', 422);
                if ($v['parentEmail'] !== '' && !filter_var($v['parentEmail'], FILTER_VALIDATE_EMAIL)) fail('Please enter a valid parent email.', 422);
                if (!valid_mobile($v['parentPhone'])) fail('Please enter a valid 10-digit parent mobile number.', 422);
                if ($v['parentPhone'] === $row['phone']) fail('Parent mobile should be different from your own number.', 422);
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v['dob']) || strtotime($v['dob']) > strtotime('-14 years')) fail('Please enter a valid date of birth.', 422);
                foreach (['pct12', 'pct10'] as $k) {
                    if (!is_numeric($v[$k]) || $v[$k] < 33 || $v[$k] > 100) fail('Please enter percentages between 33 and 100.', 422);
                }
            } elseif ($v['program'] !== '' && !isset(cfg('programs')[$v['program']])) {
                $v['program'] = $row['program'];
            }
            $v['submitted'] = $draft ? !empty($d['details']['submitted']) : true;
            if (!$draft) $v['at'] = date('c');
            elseif (!empty($d['details']['at'])) $v['at'] = $d['details']['at'];

            $row = save_step((int) $row['id'], 'details', $v);
            if (!$draft) {
                $sets = ['name = ?', 'email = ?', 'program = ?'];
                db()->prepare('UPDATE applicants SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute([$v['name'], $v['email'], $v['program'], $row['id']]);
                $row = applicant_by_id((int) $row['id']);
                log_activity((int) $row['id'], 'details_submitted', 'Student details submitted');
                crm_queue($row, 'details');
            }
            user_out($row);
        }

        /* ------------------------------------------------ 2. fee */
        case 'pay': {
            $row = me_or_401();
            $d = require_step($row, 'fee');
            if (!empty($d['fee']['paid'])) user_out($row);
            if (cfg('payment_mode') !== 'demo') fail('Online payment is not available yet. Please contact admissions to pay the application fee.', 409);
            $due = fee_due($row, 'fee');
            $fee = ['paid' => true, 'amount' => $due, 'txn' => 'DEMO' . strtoupper(bin2hex(random_bytes(4))), 'at' => date('c'), 'method' => 'Demo payment'] + fee_discount_fields($row, (float) $due);
            $row = save_step((int) $row['id'], 'fee', $fee);
            log_activity((int) $row['id'], 'fee_paid', 'Demo payment ' . $fee['txn']);
            user_out($row);
        }

        /*
         * Referral code on the payment page. Before the application fee is paid, a student can apply a
         * consultant's referral code, switch to another code, or remove it. Once the fee is paid it is locked.
         * The discount itself is whatever that consultant has chosen (app_fee_quote) — the application fee only.
         */
        case 'apply_code': {
            $row = me_or_401();
            $d = require_step($row, 'fee');
            if (!empty($d['fee']['paid'])) fail('Your application fee is already paid.', 409);
            if (!rate_limit('code:' . $row['id'], 10, 3600)) fail('Too many tries. Please wait a while and try again.', 429);
            $code = cbc_ref_normalize(input()['code'] ?? '');
            $inf = $code !== null ? influencer_by_code($code) : null;
            if (!$inf) fail('This referral code is not valid. Please check it and try again.', 422);
            $same = !empty($row['influencer_id']) && (int) $row['influencer_id'] === (int) $inf['id'];
            if (!$same) {
                $prev = (string) ($row['referral_code'] ?? '');
                // a browser id so this student counts as one visitor of the consultant (see influencer_visitors)
                $vid = preg_match('/^[a-f0-9]{32}$/', (string) ($_COOKIE['cbc_vid'] ?? '')) ? $_COOKIE['cbc_vid'] : bin2hex(random_bytes(16));
                $st = db()->prepare('UPDATE applicants SET influencer_id = ?, referral_code = ?, referred_at = NOW(), ref_visitor = ? WHERE id = ?');
                $st->execute([$inf['id'], $inf['code'], $vid, $row['id']]);
                if (!empty($d['fee'])) save_step((int) $row['id'], 'fee', null); // clear any unpaid order for the old price
                log_activity((int) $row['id'], 'referred', $prev !== ''
                    ? 'Changed referral code at payment: ' . $prev . ' → ' . $inf['name'] . ' (' . $inf['code'] . ')'
                    : 'Entered referral code at payment: ' . $inf['name'] . ' (' . $inf['code'] . ')');
                $row = applicant_by_id((int) $row['id']);
            }
            $q = app_fee_quote($row);
            out(['ok' => true, 'user' => client_view($row), 'message' => $q['discount']
                ? 'Referral code ' . $inf['code'] . ' applied — ₹' . number_format($q['discount']) . ' off. You pay ₹' . number_format($q['due']) . '.'
                : 'Referral code ' . $inf['code'] . ' added. This code does not include a discount right now.']);
        }

        case 'remove_code': {
            $row = me_or_401();
            $d = require_step($row, 'fee');
            if (!empty($d['fee']['paid'])) fail('Your application fee is already paid.', 409);
            if (!empty($row['influencer_id']) || !empty($row['referral_code'])) {
                $prev = (string) ($row['referral_code'] ?? '');
                db()->prepare('UPDATE applicants SET influencer_id = NULL, referral_code = NULL, referred_at = NULL, ref_visitor = NULL WHERE id = ?')
                    ->execute([$row['id']]);
                if (!empty($d['fee'])) save_step((int) $row['id'], 'fee', null); // clear any unpaid order for the old price
                log_activity((int) $row['id'], 'referral_removed', 'Removed referral code at payment' . ($prev !== '' ? ': ' . $prev : ''));
                $row = applicant_by_id((int) $row['id']);
            }
            out(['ok' => true, 'user' => client_view($row), 'message' => 'Referral code removed.']);
        }

        /* ------------------------------------------------ 8. registration fee (after an offer) */
        case 'pay_registration': { // demo mode only — real payments go through pay_atom with for=registration
            $row = me_or_401();
            $d = require_step($row, 'registration');
            if (!offer_accepted($d)) fail('The registration fee is only for students who have been offered a seat.', 409);
            if (!empty($d['registration']['paid'])) user_out($row);
            if (cfg('payment_mode') !== 'demo') fail('Online payment is not available yet. Please contact admissions to pay the registration fee.', 409);
            $reg = ['paid' => true, 'amount' => fee_amount('registration'), 'txn' => 'DEMO' . strtoupper(bin2hex(random_bytes(4))), 'at' => date('c'), 'method' => 'Demo payment'];
            $row = save_step((int) $row['id'], 'registration', $reg);
            log_activity((int) $row['id'], 'registration_paid', 'Demo payment ' . $reg['txn']);
            user_out($row);
        }

        case 'pay_order': { // Razorpay: create (or reuse) the order the checkout popup pays
            $row = me_or_401();
            $d = require_step($row, 'fee');
            if (!empty($d['fee']['paid'])) user_out($row);
            if (!rzp_enabled()) fail('Online payment is not available yet. Please contact admissions to pay the application fee.', 409);
            try {
                $o = rzp_order_for($row);
            } catch (Throwable $e) {
                fail('We could not start the payment. Please try again in a minute.', 502);
            }
            $de = $d['details'] ?? [];
            out(['ok' => true, 'checkout' => [
                'key' => rzp_cfg('key_id'), 'order_id' => $o['id'], 'amount' => $o['amount'], 'currency' => 'INR',
                'name' => 'Career Buddy College+', 'description' => 'Application fee',
                'prefill' => ['name' => (string) ($de['name'] ?? $row['name']), 'email' => (string) (($de['email'] ?? '') ?: $row['email']), 'contact' => '+91' . $row['phone']],
                'notes' => ['applicant_id' => (string) $row['id']],
                'theme' => ['color' => '#249038'],
            ]]);
        }

        case 'pay_atom': { // NTT Data (Atom): get a payment token for the checkout popup (application fee or registration fee)
            $row = me_or_401();
            $purpose = (input()['for'] ?? '') === 'registration' ? 'registration' : 'fee';
            $d = require_step($row, $purpose);
            if (!empty($d[$purpose]['paid'])) user_out($row);
            if ($purpose === 'registration' && !offer_accepted($d)) fail('The registration fee is only for students who have been offered a seat.', 409);
            if (!atom_enabled()) fail('Online payment is not available yet. Please contact admissions to pay the ' . ($purpose === 'registration' ? 'registration' : 'application') . ' fee.', 409);
            if (!rate_limit('atom:' . $row['id'], 20, 3600)) fail('Too many payment attempts. Please wait a few minutes and try again.', 429);
            try {
                $t = atom_create_token($row, $purpose);
            } catch (Throwable $e) {
                app_log('pay_atom failed', ['applicant' => $row['id'], 'error' => $e->getMessage()]);
                fail('We could not start the payment. Please try again in a minute.', 502);
            }
            out(['ok' => true, 'atom' => [
                'script' => atom_checkout_js(), 'env' => atom_is_uat() ? 'uat' : 'prod',
                'options' => [
                    'atomTokenId' => (string) $t['token'], 'merchId' => atom_cfg('merch_id'),
                    // exactly the email / mobile sent in the AUTH request, so NTT sees the same customer in both
                    'custEmail' => (string) $t['email'], 'custMobile' => (string) $t['mobile'],
                    'returnUrl' => cfg('base_url') . '/api/atom-return.php',
                ],
            ]]);
        }

        case 'pay_verify': { // Razorpay: the checkout popup says the payment went through — check it ourselves
            $row = me_or_401();
            require_step($row, 'fee');
            $in = input();
            $order = (string) ($in['razorpay_order_id'] ?? '');
            $payment = (string) ($in['razorpay_payment_id'] ?? '');
            if (!rzp_enabled() || !rzp_checkout_signature_ok($order, $payment, (string) ($in['razorpay_signature'] ?? ''))) {
                fail('We could not verify this payment. If money was deducted, it will be confirmed automatically within a few minutes — or contact admissions.', 400);
            }
            try {
                $row = rzp_confirm_payment((int) $row['id'], $order, $payment, 'checkout');
            } catch (Throwable $e) {
                app_log('pay_verify failed', ['applicant' => $row['id'], 'error' => $e->getMessage()]);
                fail('We could not confirm this payment yet. If money was deducted, it will be confirmed automatically within a few minutes — or contact admissions.', 409);
            }
            user_out($row);
        }

        /* ------------------------------------------------ 3. profiling */
        case 'save_profiling': {
            $row = me_or_401();
            $d = require_step($row, 'profiling');
            $in = input();
            $f = is_array($in['fields'] ?? null) ? $in['fields'] : [];
            $draft = !empty($in['draft']);
            $list = fn($x) => array_values(array_slice(array_filter(array_map(fn($s) => clean_str($s, 60), is_array($x) ? $x : []), 'strlen'), 0, 12));
            $v = [
                'why' => clean_str($f['why'] ?? '', 1500), 'achievement' => clean_str($f['achievement'] ?? '', 1500),
                'activities' => $list($f['activities'] ?? []), 'countries' => $list($f['countries'] ?? []),
                'goal' => clean_str($f['goal'] ?? '', 80), 'languages' => clean_str($f['languages'] ?? '', 120),
                'neet' => clean_str($f['neet'] ?? '', 30), 'neetScore' => clean_str($f['neetScore'] ?? '', 4),
                'influence' => clean_str($f['influence'] ?? '', 60), 'source' => clean_str($f['source'] ?? '', 60),
            ];
            if (!$draft) {
                if (mb_strlen($v['why']) < 100 || mb_strlen($v['achievement']) < 100) fail('Please write at least 100 characters for each written answer.', 422);
                if (!$v['countries']) fail('Pick at least one international track you are interested in.', 422);
                foreach (['goal', 'languages', 'neet', 'influence', 'source'] as $k) if ($v[$k] === '') fail('Please answer all questions.', 422);
            }
            $v['submitted'] = $draft ? !empty($d['profiling']['submitted']) : true;
            $v['at'] = $draft ? ($d['profiling']['at'] ?? null) : date('c');
            $row = save_step((int) $row['id'], 'profiling', $v);
            if (!$draft) log_activity((int) $row['id'], 'profiling_submitted');
            user_out($row);
        }

        /* ------------------------------------------------ 4. video essay */
        case 'video_upload': {
            $row = me_or_401();
            $d = require_step($row, 'video');
            if (!empty($d['cbcat']['status'])) fail('The video can no longer be changed after starting the test.', 409);
            $f = $_FILES['video'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $err = $f['error'] ?? UPLOAD_ERR_NO_FILE;
                fail(in_array($err, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The video is too large.' : 'The upload did not finish. Please try again.', 422);
            }
            $max = cfg('video_max_mb') * 1048576;
            if ($f['size'] <= 0 || $f['size'] > $max) fail('Videos must be smaller than ' . cfg('video_max_mb') . ' MB.', 422);
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
            $ext = ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-matroska' => 'webm', 'video/3gpp' => '3gp', 'video/x-m4v' => 'm4v'][$mime] ?? null;
            if (!$ext && $mime === 'application/octet-stream' && preg_match('/\.(mp4|mov|webm)$/i', (string) $f['name'], $m)) $ext = strtolower($m[1]);
            if (!$ext) fail('Please upload a video file (MP4, MOV or WEBM).', 422);

            $dir = storage_path('videos/' . $row['id']);
            $name = 'essay_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.' . $ext;
            if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('could not store video');
            if (!empty($d['video']['file']) && is_file(APP_ROOT . '/storage/' . $d['video']['file'])) @unlink(APP_ROOT . '/storage/' . $d['video']['file']);

            $dur = is_numeric($_POST['duration'] ?? null) ? round((float) $_POST['duration'], 1) : null;
            $v = [
                'submitted' => true, 'method' => ($_POST['method'] ?? '') === 'record' ? 'record' : 'upload',
                'fileName' => clean_str($f['name'] ?? 'video', 120), 'size' => (int) $f['size'], 'mime' => $mime,
                'duration' => $dur, 'file' => 'videos/' . $row['id'] . '/' . $name, 'at' => date('c'),
            ];
            $row = save_step((int) $row['id'], 'video', $v);
            log_activity((int) $row['id'], 'video_submitted', $v['method'] . ', ' . round($v['size'] / 1048576, 1) . ' MB');
            user_out($row);
        }

        case 'video_reset': {
            $row = me_or_401();
            $d = require_step($row, 'video');
            if (!empty($d['cbcat']['status'])) fail('The video can no longer be changed after starting the test.', 409);
            user_out(save_step((int) $row['id'], 'video', null));
        }

        /* ------------------------------------------------ 5. CBCAT */
        case 'cbcat_exempt': {
            $row = me_or_401();
            $d = require_step($row, 'cbcat');
            if ((float) ($d['details']['pct12'] ?? 0) < cfg('cbcat_exempt_pct')) fail('You are not eligible for the exemption.', 409);
            if (!empty($d['cbcat']['status'])) fail('The test has already been started.', 409);
            $row = save_step((int) $row['id'], 'cbcat', ['status' => 'exempt', 'at' => date('c')]);
            log_activity((int) $row['id'], 'cbcat_exempt', 'Class 12: ' . ($d['details']['pct12'] ?? '') . '%');
            user_out($row);
        }

        case 'cbcat_start': {
            $row = me_or_401();
            $d = require_step($row, 'cbcat');
            $c = $d['cbcat'] ?? [];
            if (($c['status'] ?? '') === 'in_test') user_out($row); // resume the same paper
            if (!empty($c['status'])) fail('The test is not available.', 409);
            $attempt = (int) ($c['attempt'] ?? 0) + 1;
            $program = (string) ($d['details']['program'] ?? $row['program']);
            $paper = cbcat_build_paper($program); // this student's own shuffled paper
            $c = [
                'status' => 'in_test', 'attempt' => $attempt, 'track' => cbcat_track($program), 'startedAt' => date('c'),
                'session' => ['idx' => 0, 'answers' => new stdClass(), 'paper' => $paper, 'endsAt' => (time() + cfg('cbcat_minutes') * 60) * 1000],
            ];
            $row = save_step((int) $row['id'], 'cbcat', $c);
            log_activity((int) $row['id'], 'cbcat_started', 'Attempt ' . $attempt . ' · ' . count($paper) . ' questions · ' . (CBCAT_TRACK_NAMES[$c['track']] ?? ''));
            user_out($row);
        }

        case 'cbcat_answer': {
            $row = me_or_401();
            $in = input();
            $i = (int) ($in['idx'] ?? -1);
            $a = (int) ($in['choice'] ?? -1);
            // lock this applicant's row so two quick answers can't overwrite each other
            $pdo = db();
            $pdo->beginTransaction();
            try {
                $st = $pdo->prepare('SELECT cbcat FROM applicants WHERE id = ? FOR UPDATE');
                $st->execute([$row['id']]);
                $c = jdecode((string) $st->fetchColumn()) ?? [];
                if (($c['status'] ?? '') !== 'in_test') { $pdo->rollBack(); fail('The test is not in progress.', 409); }
                if (time() * 1000 > $c['session']['endsAt'] + 30000) { $pdo->rollBack(); fail('Time is up.', 409); }
                $n = count($c['session']['paper'] ?? []);
                if ($i < 0 || $i >= $n || $a < 0 || $a > 3) { $pdo->rollBack(); fail('Bad answer', 422); }
                $c['session']['answers'] = (array) ($c['session']['answers'] ?? []);
                $c['session']['answers'][(string) $i] = $a;
                $c['session']['idx'] = $i;
                $pdo->prepare('UPDATE applicants SET cbcat = ? WHERE id = ?')->execute([jencode($c), $row['id']]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            out(['ok' => true, 'answered' => count($c['session']['answers'])]);
        }

        case 'cbcat_violation': {
            $row = me_or_401();
            $c = jdecode($row['cbcat']) ?? [];
            if (($c['status'] ?? '') !== 'in_test') fail('The test is not in progress.', 409);
            $in = input();
            $type = preg_replace('/[^a-z_]/', '', (string) ($in['type'] ?? '')) ?: 'unknown';
            $msg = clean_str($in['message'] ?? '', 255) ?: 'Proctoring violation';
            $snap = null;
            if (is_string($in['snap'] ?? null) && preg_match('#^data:image/jpeg;base64,([A-Za-z0-9+/=]+)$#', $in['snap'], $m)) {
                $bin = base64_decode($m[1], true);
                if ($bin !== false && strlen($bin) < 400000 && @getimagesizefromstring($bin)) {
                    storage_path('snaps/' . $row['id']);
                    $snap = 'snaps/' . $row['id'] . '/' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.jpg';
                    file_put_contents(APP_ROOT . '/storage/' . $snap, $bin);
                }
            }
            $attempt = (int) ($c['attempt'] ?? 1);
            db()->prepare('INSERT INTO cbcat_violations (applicant_id, attempt, type, message, snapshot) VALUES (?, ?, ?, ?, ?)')
                ->execute([$row['id'], $attempt, $type, $msg, $snap]);
            $count = count(cbcat_violations((int) $row['id'], $attempt));
            log_activity((int) $row['id'], 'cbcat_violation', "#$count $type: $msg");

            $disq = $count > cfg('max_warnings');
            if ($disq) {
                $fresh = jdecode(applicant_by_id((int) $row['id'])['cbcat']) ?? $c; // latest answers
                $c = cbcat_finish($fresh, 'disqualified');
                $row = save_step((int) $row['id'], 'cbcat', $c);
                log_activity((int) $row['id'], 'cbcat_disqualified', "$count violations · answered {$c['answered']}/{$c['total']}");
            } else {
                $row = applicant_by_id((int) $row['id']);
            }
            user_out($row, ['count' => $count, 'disqualified' => $disq]);
        }

        case 'cbcat_submit': {
            $row = me_or_401();
            $c = jdecode($row['cbcat']) ?? [];
            if (($c['status'] ?? '') !== 'in_test') user_out($row);
            $c = cbcat_finish($c, 'completed', !empty(input()['auto']));
            $row = save_step((int) $row['id'], 'cbcat', $c);
            log_activity((int) $row['id'], 'cbcat_submitted', "Answered {$c['answered']}/{$c['total']} · score {$c['score']}/{$c['total']} (admin only)");
            user_out($row);
        }

        case 'snapshot': { // a student's own proctoring snapshot
            $row = me_or_401();
            $st = db()->prepare('SELECT snapshot FROM cbcat_violations WHERE id = ? AND applicant_id = ?');
            $st->execute([(int) ($_GET['id'] ?? 0), $row['id']]);
            $p = $st->fetchColumn();
            $file = $p ? realpath(APP_ROOT . '/storage/' . $p) : false;
            $root = realpath(APP_ROOT . '/storage');
            if (!$file || !$root || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) { http_response_code(404); exit; }
            header('Content-Type: image/jpeg');
            header('Content-Length: ' . filesize($file));
            header('Cache-Control: private, max-age=86400');
            readfile($file);
            exit;
        }

        /* ------------------------------------------------ 6. interview */
        case 'interview_book': {
            $row = me_or_401();
            $d = require_step($row, 'interview');
            if (($d['interview']['status'] ?? '') === 'completed') fail('Your interview is already done.', 409);
            $slot = strtotime((string) (input()['slot'] ?? ''));
            if (!$slot || !interview_slot_bookable($slot)) fail('That slot is not available any more. Please pick another one.', 422, ['code' => 'slot_invalid']);
            if (!interview_lock_slot((int) $row['id'], $slot)) {
                fail('Sorry — another student has just booked this slot. Please choose a different time.', 409, ['code' => 'slot_taken']);
            }
            $rebooked = !empty($d['interview']['slot']);
            // the admissions team creates the Google Meet link and adds it in the admin panel; a link they already added is kept
            $keep = !empty($d['interview']['link']) ? ['link' => $d['interview']['link']] : [];
            $row = save_step((int) $row['id'], 'interview', ['status' => 'scheduled', 'slot' => date('c', $slot), 'booked_at' => date('c')] + $keep);
            log_activity((int) $row['id'], 'interview_booked', date('D d M, g:i A', $slot));
            // answer the student first, then email the student + the admissions team (so nobody waits for the mail server)
            respond_then(['ok' => true, 'user' => client_view($row)], function () use ($row, $slot, $rebooked) {
                $fresh = applicant_by_id((int) $row['id']);
                notify_student_interview($fresh, $slot, $rebooked ? 'updated' : 'booked');
                notify_interview_booked($fresh, $slot, $rebooked);
            });
        }

        case 'interview_slots': { // the week's slots, with which ones are already booked
            $row = me_or_401();
            require_step($row, 'interview');
            $taken = interview_taken_slots();
            $minTs = time() + cfg('interview.min_notice_minutes') * 60;
            $days = [];
            foreach (interview_slot_grid() as $date => $times) {
                $slots = [];
                foreach ($times as $t) {
                    if ($t < $minTs) continue; // too soon
                    $owner = $taken[$t] ?? null;
                    $slots[] = ['at' => date('c', $t), 'end' => date('c', $t + cfg('interview.step') * 60), 'state' => $owner === null ? 'free' : ($owner === (int) $row['id'] ? 'mine' : 'taken')];
                }
                if ($slots) $days[] = ['date' => $date, 'slots' => $slots];
                if (count($days) >= cfg('interview.days')) break; // always a full week of days that still have slots
            }
            out(['ok' => true, 'days' => $days]);
        }

        case 'interview_reschedule': {
            $row = me_or_401();
            $d = require_step($row, 'interview');
            if (($d['interview']['status'] ?? '') !== 'scheduled') fail('No interview to reschedule.', 409);
            interview_release_slot((int) $row['id']); // the old slot becomes free for other students
            $row = save_step((int) $row['id'], 'interview', ['status' => null, 'slot' => $d['interview']['slot']] + (!empty($d['interview']['link']) ? ['link' => $d['interview']['link']] : []));
            log_activity((int) $row['id'], 'interview_reschedule');
            user_out($row);
        }

        /* ------------------------------------------------ demo tools (this computer only) */
        case 'demo': {
            if (!is_local()) fail('Not available', 404);
            $row = me_or_401();
            $d = app_data($row);
            $what = (string) (input()['what'] ?? '');
            if ($what === 'reset') {
                interview_release_slot((int) $row['id']);
                foreach (STEP_IDS as $s) $row = save_step((int) $row['id'], $s, null);
                db()->prepare('DELETE FROM cbcat_violations WHERE applicant_id = ?')->execute([$row['id']]);
            } elseif ($what === 'interview_done' && ($d['interview']['status'] ?? '') === 'scheduled') {
                $row = save_step((int) $row['id'], 'interview', array_merge($d['interview'], ['status' => 'completed', 'at' => date('c')]));
            } elseif ($what === 'result' && in_array(input()['decision'] ?? '', ['accepted', 'waitlist', 'rejected'], true) && step_unlocked('result', $d)) {
                $row = save_step((int) $row['id'], 'result', ['decision' => input()['decision'], 'at' => date('c')]);
            } elseif ($what === 'reattempt' && ($d['cbcat']['status'] ?? '') === 'disqualified') {
                $row = save_step((int) $row['id'], 'cbcat', ['status' => null, 'attempt' => (int) ($d['cbcat']['attempt'] ?? 1)]);
            } else {
                fail('Not possible right now', 409);
            }
            log_activity((int) $row['id'], 'demo_' . $what);
            user_out($row);
        }

        default:
            fail('Unknown action', 404);
    }
} catch (Throwable $e) {
    app_log('API error', ['action' => $_GET['action'] ?? '', 'error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
    fail('Something went wrong on our side. Please try again.', 500);
}
