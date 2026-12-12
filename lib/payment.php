<?php
/*
 * Razorpay — online payment of the application fee.
 *
 * Flow: the student presses Pay → we create a Razorpay order on the server (amount set here, never by the browser)
 * → Razorpay's checkout popup takes the payment (UPI, cards, net banking, wallets) → the browser sends back the
 * payment id + signature, which we check with the secret key and confirm with Razorpay before marking the fee paid.
 * The webhook (api/razorpay-webhook.php) marks it paid too, in case the student closes the page right after paying.
 */
declare(strict_types=1);

function rzp_cfg(string $k): string { return (string) (cfg('razorpay')[$k] ?? ''); }

/** online payment is on only when the mode is 'razorpay' and the keys are filled in */
function rzp_enabled(): bool
{
    return cfg('payment_mode') === 'razorpay' && rzp_cfg('key_id') !== '' && rzp_cfg('key_secret') !== '';
}

function rzp_test_mode(): bool { return str_starts_with(rzp_cfg('key_id'), 'rzp_test_'); }

/** call the Razorpay API; returns the decoded JSON or throws with Razorpay's own error message */
function rzp_api(string $method, string $path, ?array $body = null): array
{
    $ch = curl_init('https://api.razorpay.com/v1' . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_USERPWD        => rzp_cfg('key_id') . ':' . rzp_cfg('key_secret'),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
    ] + ($body !== null ? [CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)] : []));
    $raw = curl_exec($ch);
    $err = $raw === false ? curl_error($ch) : '';
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    if ($raw === false || $code < 200 || $code >= 300 || !is_array($j)) {
        $msg = $err ?: ($j['error']['description'] ?? "HTTP $code");
        app_log('Razorpay API failed', ['path' => $path, 'http' => $code, 'error' => $msg]);
        throw new RuntimeException('Razorpay: ' . $msg);
    }
    return $j;
}

/** the order for this student's fee — an unpaid order created in the last 12 hours is reused */
function rzp_order_for(array $row): array
{
    $fee = app_data($row)['fee'] ?? [];
    $amount = fee_due($row, 'fee') * 100; // paise — application fee after any referral discount
    if (!empty($fee['order']) && (int) ($fee['order_amount'] ?? 0) === $amount && strtotime((string) ($fee['order_at'] ?? '')) > time() - 12 * 3600) {
        return ['id' => $fee['order'], 'amount' => $amount];
    }
    $o = rzp_api('POST', '/orders', [
        'amount'   => $amount,
        'currency' => 'INR',
        'receipt'  => 'APP-' . $row['id'] . '-' . time(),
        'notes'    => ['applicant_id' => (string) $row['id'], 'phone' => (string) $row['phone'], 'purpose' => 'Application fee'],
    ]);
    save_step((int) $row['id'], 'fee', ['paid' => false, 'order' => $o['id'], 'order_amount' => $amount, 'order_at' => date('c')]);
    return ['id' => $o['id'], 'amount' => $amount];
}

/** the signature Razorpay's checkout returns: HMAC-SHA256 of "order_id|payment_id" with the key secret */
function rzp_checkout_signature_ok(string $orderId, string $paymentId, string $signature): bool
{
    return $signature !== '' && hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, rzp_cfg('key_secret')), $signature);
}

function rzp_webhook_signature_ok(string $body, string $signature): bool
{
    $secret = rzp_cfg('webhook_secret');
    return $secret !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
}

/**
 * Confirm a payment with Razorpay and mark the fee paid. Safe to call twice (checkout + webhook):
 * the second call finds the fee already paid and does nothing. Returns the updated applicant row.
 */
function rzp_confirm_payment(int $applicantId, string $orderId, string $paymentId, string $via): array
{
    $row = applicant_by_id($applicantId);
    if (!$row) throw new RuntimeException('Applicant not found');
    $fee = app_data($row)['fee'] ?? [];
    if (!empty($fee['paid'])) return $row;
    if (($fee['order'] ?? '') !== $orderId) throw new RuntimeException('This payment is for a different order.');

    $p = rzp_api('GET', '/payments/' . rawurlencode($paymentId));
    if (($p['order_id'] ?? '') !== $orderId) throw new RuntimeException('This payment is for a different order.');
    if (($p['status'] ?? '') === 'authorized') { // auto-capture is off in the Razorpay dashboard: capture it now
        $p = rzp_api('POST', '/payments/' . rawurlencode($paymentId) . '/capture', ['amount' => (int) $p['amount'], 'currency' => 'INR']);
    }
    if (($p['status'] ?? '') !== 'captured') throw new RuntimeException('The payment has not gone through yet (status: ' . ($p['status'] ?? '?') . ').');
    if ((int) $p['amount'] + 0.001 < fee_min_accepted($row, isset($fee['order_amount']) ? $fee['order_amount'] / 100 : null) * 100) throw new RuntimeException('The amount paid does not match the fee.');

    // mark it paid only if nobody else (checkout vs webhook) did in the same moment
    $method = 'Razorpay' . (!empty($p['method']) ? ' · ' . strtoupper((string) $p['method']) : '') . (rzp_test_mode() ? ' (TEST)' : '');
    $new = ['paid' => true, 'amount' => intdiv((int) $p['amount'], 100), 'txn' => $paymentId, 'order' => $orderId, 'method' => $method, 'at' => date('c')];
    $new += fee_discount_fields($row, (float) $new['amount']);
    $st = db()->prepare("UPDATE applicants SET fee = ? WHERE id = ? AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(fee, '$.paid')), 'false') <> 'true'");
    $st->execute([jencode($new), $applicantId]);
    if ($st->rowCount() === 1) {
        $row = save_step($applicantId, 'fee', $new); // refreshes the progress columns
        log_activity($applicantId, 'fee_paid', "₹{$new['amount']} online · $method · $paymentId ($via)");
    }
    return applicant_by_id($applicantId);
}
