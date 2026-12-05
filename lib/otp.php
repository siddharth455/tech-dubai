<?php
/*
 * One-time passwords for sign-up / login, delivered on WhatsApp through Exotel.
 * Codes are stored only as hashes, expire after 10 minutes and burn after 5 wrong tries.
 */
declare(strict_types=1);

function exotel_configured(): bool
{
    $e = cfg('exotel') ?? [];
    foreach (['api_key', 'api_token', 'sid', 'from', 'template'] as $k) {
        if (empty($e[$k])) return false;
    }
    return true;
}

/** @return array{ok: bool, ref: ?string, error: ?string} */
function exotel_send_whatsapp_otp(string $phone10, string $code): array
{
    $e = cfg('exotel');
    $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]]];
    if (!empty($e['copy_button'])) {
        $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]];
    }
    $body = [
        'whatsapp' => [
            'messages' => [[
                'from' => $e['from'],
                'to' => '+91' . $phone10,
                'content' => [
                    'type' => 'template',
                    'template' => [
                        'name' => $e['template'],
                        'language' => ['code' => $e['language'] ?: 'en'], // same shape as the working Exotel integration
                        'components' => $components,
                    ],
                ],
            ]],
        ],
    ];

    $url = 'https://' . $e['subdomain'] . '/v2/accounts/' . rawurlencode($e['sid']) . '/messages';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_USERPWD        => $e['api_key'] . ':' . $e['api_token'],
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $raw = curl_exec($ch);
    $err = $raw === false ? curl_error($ch) : '';
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $json = is_string($raw) ? json_decode($raw, true) : null;
    $msg = $json['response']['whatsapp']['messages'][0] ?? null;
    $ok = $raw !== false && $http >= 200 && $http < 300
        && (!$msg || ($msg['status'] ?? '') === 'success' || in_array((int) ($msg['code'] ?? 0), [200, 202], true));
    $ref = $msg['data']['sid'] ?? ($json['request_id'] ?? null);

    if (!$ok) {
        app_log('Exotel WhatsApp OTP failed', ['phone' => '******' . substr($phone10, -4), 'http' => $http, 'error' => $err, 'body' => mb_substr((string) $raw, 0, 600)]);
        return ['ok' => false, 'ref' => null, 'error' => $err ?: ('HTTP ' . $http)];
    }
    return ['ok' => true, 'ref' => is_string($ref) ? mb_substr($ref, 0, 120) : null, 'error' => null];
}

/**
 * Create + deliver a code. Returns ['ok'=>true,'channel'=>'whatsapp'|'screen','code'=>?string]
 * 'screen' (code returned to the page) only happens on this computer when WhatsApp isn't set up.
 */
function otp_issue(string $phone, string $purpose): array
{
    $o = cfg('otp');
    $pdo = db();

    $last = $pdo->prepare('SELECT created_at FROM otp_codes WHERE phone = ? ORDER BY id DESC LIMIT 1');
    $last->execute([$phone]);
    $lastAt = $last->fetchColumn();
    if ($lastAt && time() - strtotime($lastAt) < $o['resend_after']) {
        return ['ok' => false, 'http' => 429, 'error' => 'Please wait a few seconds before requesting another code.', 'wait' => $o['resend_after'] - (time() - strtotime($lastAt))];
    }
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM otp_codes WHERE phone = ? AND created_at > (NOW() - INTERVAL 1 HOUR)');
    $cnt->execute([$phone]);
    if ((int) $cnt->fetchColumn() >= $o['per_hour']) {
        return ['ok' => false, 'http' => 429, 'error' => 'Too many codes requested for this number. Please try again in an hour.'];
    }

    $code = (string) random_int(100000, 999999);
    $channel = 'whatsapp';
    $ref = null;
    if (exotel_configured()) {
        $sent = exotel_send_whatsapp_otp($phone, $code);
        if (!$sent['ok']) return ['ok' => false, 'http' => 502, 'error' => 'We could not send the code on WhatsApp right now. Please try again in a minute.'];
        $ref = $sent['ref'];
    } elseif (is_local()) {
        $channel = 'screen';
    } else {
        app_log('OTP requested but Exotel WhatsApp is not configured');
        return ['ok' => false, 'http' => 503, 'error' => 'Verification is temporarily unavailable. Please contact admissions.'];
    }

    // older unused codes for this number stop working
    $pdo->prepare('UPDATE otp_codes SET consumed_at = NOW() WHERE phone = ? AND consumed_at IS NULL')->execute([$phone]);
    $pdo->prepare('INSERT INTO otp_codes (phone, purpose, code_hash, channel, provider_ref, ip, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$phone, $purpose, password_hash($code, PASSWORD_DEFAULT), $channel, $ref, client_ip(), date('Y-m-d H:i:s', time() + $o['ttl'])]);

    return ['ok' => true, 'channel' => $channel, 'code' => $channel === 'screen' ? $code : null, 'resendIn' => $o['resend_after']];
}

/** @return array{ok: bool, purpose?: string, error?: string} */
function otp_check(string $phone, string $code, string $purpose): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM otp_codes WHERE phone = ? AND purpose = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1');
    $st->execute([$phone, $purpose]);
    $row = $st->fetch();
    if (!$row || strtotime($row['expires_at']) < time()) return ['ok' => false, 'error' => 'This code has expired. Please request a new one.'];
    if ($row['attempts'] >= cfg('otp.max_attempts')) return ['ok' => false, 'error' => 'Too many wrong attempts. Please request a new code.'];

    if (!preg_match('/^\d{6}$/', $code) || !password_verify($code, $row['code_hash'])) {
        $pdo->prepare('UPDATE otp_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
        $left = cfg('otp.max_attempts') - $row['attempts'] - 1;
        return ['ok' => false, 'error' => $left > 0 ? "Incorrect code. $left attempt" . ($left > 1 ? 's' : '') . ' left.' : 'Too many wrong attempts. Please request a new code.'];
    }
    $pdo->prepare('UPDATE otp_codes SET consumed_at = NOW() WHERE id = ?')->execute([$row['id']]);
    return ['ok' => true, 'purpose' => $row['purpose']];
}
