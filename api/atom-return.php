<?php
/*
 * NTT Data (Atom) return URL — after the student pays, Atom's checkout POSTs the encrypted result here
 * (fields: encData, merchId). We check and record it, then send the student back to the application.
 *
 * This request comes from Atom's page, so the student's login cookie may not be sent (SameSite):
 * the applicant is found from our merchTxnId inside the signed response, not from the session.
 */
declare(strict_types=1);

require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/crm.php';
require __DIR__ . '/../lib/applicant.php';
require __DIR__ . '/../lib/atom.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$status = 'failed';
$purpose = '';
// atomcheckout.js posts encData; its "cancel" path posts encDatares=cancelTransaction instead
$enc = trim((string) ($_POST['encData'] ?? $_GET['encData'] ?? $_POST['encDatares'] ?? ''));
$enc = preg_replace('/\s+/', '', $enc) ?? '';
if (in_array($enc, ['cancelTransaction', 'sessionTimeout'], true)) {
    $status = 'cancelled';
} elseif ($enc !== '') {
    try {
        $r = atom_handle_response($enc);
        $status = $r['status'];
        $purpose = (string) ($r['purpose'] ?? '');
    } catch (Throwable $e) {
        // log the shape of what arrived (still encrypted, so safe to log a prefix) to diagnose format problems
        app_log('Atom return failed', ['error' => $e->getMessage(), 'method' => $_SERVER['REQUEST_METHOD'] ?? '',
            'keys' => array_keys($_POST + $_GET), 'len' => strlen($enc), 'head' => substr($enc, 0, 40),
            'referer' => $_SERVER['HTTP_REFERER'] ?? '']);
        $status = 'error';
    }
} else {
    app_log('Atom return without encData', ['method' => $_SERVER['REQUEST_METHOD'] ?? '', 'keys' => array_keys($_POST + $_GET),
        'referer' => $_SERVER['HTTP_REFERER'] ?? '']);
}
app_log('Atom return', ['status' => $status, 'purpose' => $purpose]);

// back to the application. Atom may land here in three places:
//  - the student's own tab (normal: atomcheckout.js submits the form from our page) → just navigate;
//  - Atom's iframe inside our page → navigate the top window;
//  - Atom's separate payment window ("Click on Payment Option" → new window, e.g. Bharat QR) → tell the student's
//    original tab (our origin, reachable as opener.top) to go to the result, then close this window.
$url = cfg('base_url') . '/application.php?payment=' . rawurlencode($status) . ($purpose === 'registration' ? '&for=registration' : '');
$js = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$origin = json_encode((string) preg_replace('#^(https?://[^/]+).*$#', '$1', cfg('base_url')), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
$h = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Returning to your application…</title><meta http-equiv="refresh" content="2;url=<?= $h ?>"></head>
<body style="font-family:system-ui,sans-serif;text-align:center;padding:60px 20px">
<p>Returning to your application…</p><p><a href="<?= $h ?>" target="_top">Click here if nothing happens</a></p>
<script>
(function () {
  var url = <?= $js ?>, origin = <?= $origin ?>;
  var opener = null;
  var fromUs = (document.referrer || '').indexOf(origin + '/') === 0; // posted by our own page = the normal flow
  try { opener = !fromUs && window.opener && !window.opener.closed ? (window.opener.top || window.opener) : null; } catch (e) { opener = null; }
  if (opener && opener !== window) {
    try { opener.postMessage({ type: 'cbc-atom-return', url: url }, origin); } catch (e) {}
    try { opener.location.href = url; } catch (e) {} // direct navigation where the browser allows it
    setTimeout(function () { try { window.close(); } catch (e) {} location.replace(url); }, 400);
    return;
  }
  try { (window.top || window).location.replace(url); } catch (e) { location.replace(url); }
})();
</script>
</body></html>
