<?php
/*
 * Razorpay webhook — marks the application fee paid even if the student closed the page right after paying.
 * Razorpay dashboard → Settings → Webhooks → URL: https://your-site/api/razorpay-webhook.php
 *   events: payment.captured, order.paid · secret: the same value as razorpay.webhook_secret in config/env.php
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/crm.php';
require __DIR__ . '/../lib/applicant.php';
require __DIR__ . '/../lib/payment.php';

header('Content-Type: application/json');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); exit('{"ok":false}'); }

$body = (string) file_get_contents('php://input');
if (!rzp_webhook_signature_ok($body, (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? ''))) {
    app_log('Razorpay webhook: bad signature');
    http_response_code(400);
    exit('{"ok":false}');
}

$ev = json_decode($body, true) ?: [];
$p = $ev['payload']['payment']['entity'] ?? [];
if (!in_array($ev['event'] ?? '', ['payment.captured', 'order.paid'], true) || empty($p['id']) || empty($p['order_id'])) exit('{"ok":true}');

// find the student: the order notes carry the applicant id; fall back to the stored order id
$id = (int) ($p['notes']['applicant_id'] ?? 0);
if (!$id) {
    $st = db()->prepare("SELECT id FROM applicants WHERE JSON_UNQUOTE(JSON_EXTRACT(fee, '$.order')) = ?");
    $st->execute([$p['order_id']]);
    $id = (int) $st->fetchColumn();
}
if (!$id) { app_log('Razorpay webhook: no applicant for order', ['order' => $p['order_id']]); exit('{"ok":true}'); }

try {
    rzp_confirm_payment($id, (string) $p['order_id'], (string) $p['id'], 'webhook');
} catch (Throwable $e) {
    app_log('Razorpay webhook: could not confirm', ['applicant' => $id, 'error' => $e->getMessage()]);
    http_response_code(500); // Razorpay retries later
    exit('{"ok":false}');
}
echo '{"ok":true}';
