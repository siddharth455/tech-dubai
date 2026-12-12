<?php
/*
 * NTT Data Payment Services (Atom "AIPAY") — online payment of the application fee.
 *
 * Flow:
 *   1. Student presses Pay → api/app.php?action=pay_atom → atom_create_token(): we build the payment request
 *      (amount set here, never by the browser), AES-encrypt it and POST it to Atom's AUTH API → Atom returns an atomTokenId.
 *   2. The browser opens Atom's checkout popup (atomcheckout.js) with that token. The student pays (UPI, cards, NB, wallets).
 *   3. Atom POSTs the encrypted result to api/atom-return.php → atom_handle_response(): decrypt, check the HMAC
 *      signature with the response hash key, check merchant / transaction / amount, then mark the fee paid.
 *
 * Encryption (Atom spec): AES-256-CBC, key = PBKDF2-HMAC-SHA512(password = AES key, salt = AES key, 65536 rounds, 32 bytes),
 * IV = bytes 0x00..0x0F, ciphertext as upper-case hex.
 */
declare(strict_types=1);

function atom_cfg(string $k): string { return (string) (cfg('atom')[$k] ?? ''); }

/** online payment is on only when the mode is 'atom' and the keys are filled in */
function atom_enabled(): bool
{
    return cfg('payment_mode') === 'atom' && atom_cfg('merch_id') !== '' && atom_cfg('aes_req_key') !== '' && atom_cfg('aes_res_key') !== '';
}

function atom_is_uat(): bool { return atom_cfg('env') === 'uat'; }

function atom_auth_url(): string
{
    return atom_is_uat() ? 'https://caller.atomtech.in/ots/aipay/auth' : atom_cfg('auth_url');
}

function atom_checkout_js(): string
{
    return atom_is_uat() ? 'https://pgtest.atomtech.in/staticdata/ots/js/atomcheckout.js' : atom_cfg('checkout_js');
}

function atom_aes_key(string $key): string
{
    return hash_pbkdf2('sha512', $key, $key, 65536, 32, true);
}

function atom_iv(): string { return implode('', array_map('chr', range(0, 15))); }

function atom_encrypt(string $plain, string $key): string
{
    $c = openssl_encrypt($plain, 'AES-256-CBC', atom_aes_key($key), OPENSSL_RAW_DATA, atom_iv());
    if ($c === false) throw new RuntimeException('Atom: encryption failed');
    return strtoupper(bin2hex($c));
}

function atom_decrypt(string $hex, string $key): string
{
    $hex = trim($hex);
    if ($hex === '' || !ctype_xdigit($hex) || strlen($hex) % 2) throw new RuntimeException('Atom: response is not encrypted data');
    $p = openssl_decrypt((string) hex2bin($hex), 'AES-256-CBC', atom_aes_key($key), OPENSSL_RAW_DATA, atom_iv());
    if ($p === false) throw new RuntimeException('Atom: could not decrypt the response (check the AES response key)');
    return $p;
}

function atom_money($n): string { return number_format((float) $n, 2, '.', ''); }

/**
 * our transaction id: CBC<applicant id>T<unix time> for the application fee, CBC<applicant id>R<unix time> for the
 * registration fee — the applicant and what was paid for are found from it when Atom answers
 */
function atom_txn_id(int $applicantId, string $purpose = 'fee'): string { return 'CBC' . $applicantId . ($purpose === 'registration' ? 'R' : 'T') . time(); }

function atom_applicant_from_txn(string $txn): int
{
    return preg_match('/^CBC(\d+)[TR]\d+$/', $txn, $m) ? (int) $m[1] : 0;
}

/** 'fee' or 'registration' — the step a transaction pays for */
function atom_purpose_from_txn(string $txn): string
{
    return preg_match('/^CBC\d+R\d+$/', $txn) ? 'registration' : 'fee';
}

/**
 * Ask Atom for a payment token for this student's fee. A NEW token (and transaction id) every time:
 * once a payment option has been tried with a token, NTT Data treats that transaction as used/failed,
 * so reusing it makes every retry fail. Returns [token, txnId, amount, email, mobile].
 */
function atom_create_token(array $row, string $purpose = 'fee'): array
{
    $amount = fee_due($row, $purpose); // application fee after any referral discount

    $d = app_data($row)['details'] ?? [];
    $email = trim((string) (($d['email'] ?? '') ?: ($row['email'] ?? '')));
    $mobile = substr(preg_replace('/\D/', '', (string) $row['phone']) ?? '', -10);
    $txn = atom_txn_id((int) $row['id'], $purpose);

    $payload = ['payInstrument' => [
        'headDetails'  => ['version' => 'OTSv1.1', 'api' => 'AUTH', 'platform' => 'FLASH'],
        'merchDetails' => ['merchId' => atom_cfg('merch_id'), 'userId' => '', 'password' => atom_cfg('txn_password'), 'merchTxnId' => $txn, 'merchTxnDate' => date('Y-m-d H:i:s')],
        'payDetails'   => ['amount' => atom_money($amount), 'product' => atom_cfg('product_id'), 'custAccNo' => (string) $row['id'], 'txnCurrency' => 'INR'],
        'custDetails'  => ['custEmail' => $email, 'custMobile' => $mobile],
        'extras'       => ['udf1' => (string) $row['id'], 'udf2' => $purpose === 'registration' ? 'Registration fee' : 'Application fee', 'udf3' => '', 'udf4' => '', 'udf5' => ''],
    ]];
    $encData = atom_encrypt(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), atom_cfg('aes_req_key'));

    $ch = curl_init(atom_auth_url());
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => 'encData=' . $encData . '&merchId=' . rawurlencode(atom_cfg('merch_id')),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 25,
    ]);
    $raw = curl_exec($ch);
    $err = $raw === false ? curl_error($ch) : '';
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        app_log('Atom AUTH failed', ['http' => $code, 'error' => $err, 'body' => is_string($raw) ? substr($raw, 0, 300) : '']);
        throw new RuntimeException('Atom: ' . ($err ?: "HTTP $code"));
    }

    parse_str(trim((string) $raw), $parts);
    if (empty($parts['encData'])) {
        app_log('Atom AUTH unexpected reply', ['body' => substr((string) $raw, 0, 300)]);
        throw new RuntimeException('Atom: unexpected reply');
    }
    $j = json_decode(atom_decrypt((string) $parts['encData'], atom_cfg('aes_res_key')), true);
    $status = (string) ($j['responseDetails']['txnStatusCode'] ?? '');
    if ($status !== 'OTS0000' || empty($j['atomTokenId'])) {
        app_log('Atom AUTH refused', ['status' => $status, 'message' => $j['responseDetails']['txnMessage'] ?? '', 'description' => $j['responseDetails']['txnDescription'] ?? '']);
        throw new RuntimeException('Atom: ' . ($j['responseDetails']['txnDescription'] ?? $j['responseDetails']['txnMessage'] ?? 'token refused'));
    }

    $token = (string) $j['atomTokenId'];
    app_log('Atom AUTH ok', ['txn' => $txn, 'amount' => atom_money($amount), 'product' => atom_cfg('product_id'),
        'status' => $status, 'message' => $j['responseDetails']['txnMessage'] ?? '', 'description' => $j['responseDetails']['txnDescription'] ?? '']);
    save_step((int) $row['id'], $purpose, ['paid' => false, 'gateway' => 'atom', 'order' => $txn, 'atom_token' => $token, 'order_amount' => $amount, 'order_at' => date('c')]);
    return ['token' => $token, 'txn' => $txn, 'amount' => $amount, 'email' => $email, 'mobile' => $mobile];
}

/** Atom's response signature: HMAC-SHA512(merchId + atomTxnId + merchTxnId + totalAmount + statusCode + subChannel + bankTxnId) */
function atom_signature_ok(array $pi): bool
{
    $sig = (string) ($pi['payDetails']['signature'] ?? '');
    $sub = $pi['payModeSpecificData']['subChannel'] ?? '';
    $str = (string) ($pi['merchDetails']['merchId'] ?? '')
         . (string) ($pi['payDetails']['atomTxnId'] ?? '')
         . (string) ($pi['merchDetails']['merchTxnId'] ?? '')
         . atom_money($pi['payDetails']['totalAmount'] ?? 0)
         . (string) ($pi['responseDetails']['statusCode'] ?? '')
         . (string) (is_array($sub) ? ($sub[0] ?? '') : $sub)
         . (string) ($pi['payModeSpecificData']['bankDetails']['bankTxnId'] ?? '');
    return $sig !== '' && hash_equals(hash_hmac('sha512', $str, atom_cfg('hash_res_key')), strtolower($sig));
}

/**
 * Handle the encrypted result Atom posts back. Marks the fee paid on success (safe to call twice).
 * Returns ['status' => success|pending|failed, 'message' => …, 'applicant' => id].
 */
function atom_handle_response(string $encData): array
{
    $j = json_decode(atom_decrypt($encData, atom_cfg('aes_res_key')), true);
    $pi = $j['payInstrument'] ?? null;
    if (!is_array($pi)) throw new RuntimeException('Atom: response has no payInstrument');

    $txn = (string) ($pi['merchDetails']['merchTxnId'] ?? '');
    $status = (string) ($pi['responseDetails']['statusCode'] ?? '');
    $msg = (string) ($pi['responseDetails']['description'] ?? $pi['responseDetails']['message'] ?? '');
    $atomTxn = (string) ($pi['payDetails']['atomTxnId'] ?? '');
    $applicantId = atom_applicant_from_txn($txn);
    $purpose = atom_purpose_from_txn($txn);
    $label = $purpose === 'registration' ? 'registration fee' : 'payment';
    $act = $purpose === 'registration' ? 'registration' : 'fee';
    $logCtx = ['txn' => $txn, 'atomTxn' => $atomTxn, 'status' => $status, 'message' => $msg, 'amount' => $pi['payDetails']['amount'] ?? null, 'total' => $pi['payDetails']['totalAmount'] ?? null];

    if ((string) ($pi['merchDetails']['merchId'] ?? '') !== atom_cfg('merch_id') || !$applicantId) {
        app_log('Atom response for another merchant / unknown txn', $logCtx);
        throw new RuntimeException('Atom: response does not belong to us');
    }
    if (!atom_signature_ok($pi)) {
        app_log('Atom response signature mismatch', $logCtx + ['sub' => $pi['payModeSpecificData']['subChannel'] ?? null, 'bankTxn' => $pi['payModeSpecificData']['bankDetails']['bankTxnId'] ?? null]);
        throw new RuntimeException('Atom: signature check failed');
    }

    $row = applicant_by_id($applicantId);
    if (!$row) throw new RuntimeException('Applicant not found');
    $fee = app_data($row)[$purpose] ?? [];
    if (!empty($fee['paid'])) return ['status' => 'success', 'message' => 'Already paid', 'applicant' => $applicantId, 'purpose' => $purpose];

    if ($status === 'OTS0551') {
        log_activity($applicantId, $act . '_pending', "NTT Data $label pending · $atomTxn ($txn)");
        return ['status' => 'pending', 'message' => $msg, 'applicant' => $applicantId, 'purpose' => $purpose];
    }
    if ($status !== 'OTS0000') {
        log_activity($applicantId, $act . '_failed', "NTT Data $label not completed · $status " . ($msg ?: '') . " · $txn");
        return ['status' => 'failed', 'message' => $msg, 'applicant' => $applicantId, 'purpose' => $purpose];
    }
    if (($fee['order'] ?? '') !== $txn) app_log('Atom paid an older transaction of this applicant', $logCtx); // still a real, signed payment
    $minOk = $purpose === 'fee'
        ? fee_min_accepted($row, ($fee['order'] ?? '') === $txn && isset($fee['order_amount']) ? (float) $fee['order_amount'] : null)
        : (float) fee_amount($purpose);
    if ((float) ($pi['payDetails']['amount'] ?? 0) + 0.001 < $minOk) {
        app_log('Atom amount lower than the fee', $logCtx);
        throw new RuntimeException('The amount paid does not match the fee.');
    }

    $sub = $pi['payModeSpecificData']['subChannel'] ?? '';
    $sub = strtoupper((string) (is_array($sub) ? ($sub[0] ?? '') : $sub));
    $method = 'NTT Data' . ($sub !== '' ? ' · ' . $sub : '') . (atom_is_uat() ? ' (TEST)' : '');
    $new = ['paid' => true, 'gateway' => 'atom', 'amount' => (float) $pi['payDetails']['amount'] + 0, 'txn' => $atomTxn, 'order' => $txn,
            'bank_txn' => (string) ($pi['payModeSpecificData']['bankDetails']['bankTxnId'] ?? ''), 'method' => $method, 'at' => date('c')];
    if ($purpose === 'fee') $new += fee_discount_fields($row, (float) $new['amount']);
    $col = $purpose === 'registration' ? 'registration' : 'fee'; // fixed column names, never from the request
    $st = db()->prepare("UPDATE applicants SET `$col` = ? WHERE id = ? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(`$col`, '$.paid')), 'false') <> 'true'");
    $st->execute([jencode($new), $applicantId]);
    if ($st->rowCount() === 1) {
        save_step($applicantId, $col, $new); // refreshes the progress columns
        log_activity($applicantId, $act . '_paid', "₹{$new['amount']} online · $method · $atomTxn ($txn)");
    }
    return ['status' => 'success', 'message' => $msg, 'applicant' => $applicantId, 'purpose' => $purpose];
}
