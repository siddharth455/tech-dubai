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
$enc = (string) ($_POST['encData'] ?? $_GET['encData'] ?? '');
if ($enc !== '') {
    try {
        $r = atom_handle_response($enc);
        $status = $r['status'];
        $purpose = (string) ($r['purpose'] ?? '');
    } catch (Throwable $e) {
        app_log('Atom return failed', ['error' => $e->getMessage()]);
        $status = 'error';
    }
} else {
    app_log('Atom return without encData', ['method' => $_SERVER['REQUEST_METHOD'] ?? '', 'keys' => array_keys($_POST)]);
}

// back to the application (break out of Atom's popup frame if we were loaded inside it)
$url = cfg('base_url') . '/application.php?payment=' . rawurlencode($status) . ($purpose === 'registration' ? '&for=registration' : '');
$js = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$h = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Returning to your application…</title><meta http-equiv="refresh" content="2;url=<?= $h ?>"></head>
<body style="font-family:system-ui,sans-serif;text-align:center;padding:60px 20px">
<p>Returning to your application…</p><p><a href="<?= $h ?>" target="_top">Click here if nothing happens</a></p>
<script>try { (window.top || window).location.replace(<?= $js ?>); } catch (e) { location.replace(<?= $js ?>); }</script>
</body></html>
