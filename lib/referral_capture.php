<?php
/*
 * Influencer referral capture — include as the FIRST line of a public page:
 *     <?php require_once __DIR__ . '/lib/referral_capture.php'; ?>
 *
 * When someone opens a link like  https://site/?ref=PRIYA25  (or application.php?ref=PRIYA25):
 *   - the code is checked against active influencers
 *   - the visit is counted as a click (once per visitor per influencer per 24 h)
 *   - the code is remembered in a cookie while the student browses our pages from that link
 *   - FIRST influencer wins: a later link from another influencer does not replace it
 *   - a later DIRECT visit (no ?ref, arriving from outside the site) clears it, so that sign-up counts as Direct
 * The student never types anything. At sign-up the remembered code is locked onto the application.
 *
 * Self-contained and silent: any problem here is logged and ignored so it can never break the page.
 */
if (!defined('CBC_REF_COOKIE')) {
    define('CBC_REF_COOKIE', 'cbc_ref');
    define('CBC_REF_DAYS', 90);

    function cbc_ref_normalize($code): ?string
    {
        $c = strtoupper(trim((string) $code));
        return preg_match('/^[A-Z0-9]{3,20}$/', $c) ? $c : null;
    }

    function cbc_ref_set_cookie(string $name, string $value, int $days): void
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie($name, $value, ['expires' => time() + $days * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        $_COOKIE[$name] = $value;
    }

    /* A fresh visit WITHOUT ?ref (typed URL, bookmark, Google, ads, another site) is a direct visit:
     * forget any influencer remembered from an earlier visit, so the sign-up is not credited to them.
     * Moving between our own pages (Referer = this site) keeps the referral from the same visit. */
    function cbc_ref_is_new_entry(): bool
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') return false;
        // only public pages in the site root (index.php, application.php) — never api/, admin/, partner/
        if (realpath(dirname((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))) !== realpath(__DIR__ . '/..')) return false;
        $refHost = strtolower((string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_HOST));
        $ownHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
        return $refHost === '' || $refHost !== $ownHost;
    }

    (function () {
        $code = cbc_ref_normalize($_GET['ref'] ?? '');
        if (headers_sent()) return;
        if ($code === null) {
            if (isset($_COOKIE[CBC_REF_COOKIE]) && cbc_ref_is_new_entry()) {
                cbc_ref_set_cookie(CBC_REF_COOKIE, '', -1);
                unset($_COOKIE[CBC_REF_COOKIE]);
            }
            return;
        }
        try {
            $cfg = require __DIR__ . '/../config/config.php';
            $db = $cfg['db'];
            $pdo = new PDO("mysql:host={$db['host']};port={$db['port']};dbname={$db['name']};charset=utf8mb4", $db['user'], $db['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 3,
            ]);
            $st = $pdo->prepare('SELECT id, code FROM influencers WHERE code = ? AND active = 1');
            $st->execute([$code]);
            $inf = $st->fetch();
            if (!$inf) return; // unknown or disabled code: ignore

            // anonymous visitor id, only used to avoid counting the same person's repeat visits as new clicks
            $vid = preg_match('/^[a-f0-9]{32}$/', $_COOKIE['cbc_vid'] ?? '') ? $_COOKIE['cbc_vid'] : bin2hex(random_bytes(16));
            cbc_ref_set_cookie('cbc_vid', $vid, 365);
            $seen = $pdo->prepare('SELECT 1 FROM referral_clicks WHERE influencer_id = ? AND visitor = ? AND created_at > (NOW() - INTERVAL 1 DAY) LIMIT 1');
            $seen->execute([$inf['id'], $vid]);
            if (!$seen->fetchColumn()) {
                $page = basename(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '') ?: 'home';
                $pdo->prepare('INSERT INTO referral_clicks (influencer_id, visitor, landing) VALUES (?, ?, ?)')->execute([$inf['id'], $vid, substr($page, 0, 40)]);
            }

            // first influencer wins: keep an existing, still-valid referral
            $existing = cbc_ref_normalize($_COOKIE[CBC_REF_COOKIE] ?? '');
            if ($existing !== null && $existing !== $inf['code']) {
                $chk = $pdo->prepare('SELECT 1 FROM influencers WHERE code = ? AND active = 1');
                $chk->execute([$existing]);
                if ($chk->fetchColumn()) return;
            }
            cbc_ref_set_cookie(CBC_REF_COOKIE, $inf['code'], CBC_REF_DAYS);
        } catch (Throwable $e) {
            @file_put_contents(__DIR__ . '/../storage/logs/app.log', date('c') . ' referral capture failed ' . json_encode(['error' => $e->getMessage()]) . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    })();
}
