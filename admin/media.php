<?php
/* Streams applicant videos and proctoring snapshots to logged-in admins only (supports seeking). */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
require_admin();

$path = null;
$mime = 'application/octet-stream';
if (isset($_GET['video'])) {
    $row = applicant_by_id((int) $_GET['video']);
    $v = $row ? jdecode($row['video']) : null;
    if ($v && !empty($v['file'])) { $path = $v['file']; $mime = $v['mime'] ?? 'video/mp4'; }
} elseif (isset($_GET['snap'])) {
    $st = db()->prepare('SELECT snapshot FROM cbcat_violations WHERE id = ?');
    $st->execute([(int) $_GET['snap']]);
    $path = $st->fetchColumn() ?: null;
    $mime = 'image/jpeg';
}

$root = realpath(APP_ROOT . '/storage');
$file = $path ? realpath(APP_ROOT . '/storage/' . $path) : false;
if (!$file || !$root || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) { http_response_code(404); exit('Not found'); }
if ($mime === 'video/x-matroska') $mime = 'video/webm';
$allowedMimes = ['video/mp4', 'video/webm', 'video/quicktime', 'video/3gpp', 'video/x-m4v', 'image/jpeg'];
$forceDownload = !empty($_GET['download']) || !in_array($mime, $allowedMimes, true);
if (!in_array($mime, $allowedMimes, true)) $mime = 'application/octet-stream';

$size = filesize($file);
$start = 0;
$end = $size - 1;
header('Content-Type: ' . $mime);
header("Content-Security-Policy: default-src 'none'; media-src 'self'");
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=3600');
if ($forceDownload) header('Content-Disposition: attachment; filename="' . basename($file) . '"');

if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] === '' && $m[2] !== '') { $start = max(0, $size - (int) $m[2]); }
    else { $start = (int) $m[1]; if ($m[2] !== '') $end = min((int) $m[2], $size - 1); }
    if ($start > $end || $start >= $size) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206);
    header("Content-Range: bytes $start-$end/$size");
}
header('Content-Length: ' . ($end - $start + 1));

session_write_close();
$fh = fopen($file, 'rb');
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh) && !connection_aborted()) {
    $chunk = fread($fh, (int) min(262144, $left));
    if ($chunk === false) break;
    echo $chunk;
    $left -= strlen($chunk);
    flush();
}
fclose($fh);
