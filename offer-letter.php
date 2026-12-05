<?php
/*
 * Offer letter on the GNC letterhead — only for applicants whose result is "accepted".
 *   Student: offer-letter.php            (their own letter, from their login)
 *   Admin:   offer-letter.php?id=123     (any accepted applicant, from the admin login)
 * ?download=1 saves it as a PDF straight away (html2pdf in the browser); the page also has Download / Print buttons.
 */
declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/applicant.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Cache-Control: private, no-store');
header('Referrer-Policy: same-origin');

start_session();

/** a logged-in admin (same rules as admin/_inc.php: matching username, active in the last 8 hours) */
function offer_admin_ok(): bool
{
    $id = (int) ($_SESSION['admin_id'] ?? 0);
    if (!$id || (time() - (int) ($_SESSION['admin_seen'] ?? 0)) > 8 * 3600) return false;
    $st = db()->prepare('SELECT username FROM admins WHERE id = ?');
    $st->execute([$id]);
    $u = $st->fetchColumn();
    return $u !== false && hash_equals((string) ($_SESSION['admin_user'] ?? ''), (string) $u);
}

function offer_stop(int $code, string $title, string $msg): void
{
    http_response_code($code);
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . '</title>'
        . '<body style="font-family:system-ui,sans-serif;text-align:center;padding:70px 20px;color:#07111f"><h1 style="font-size:1.4rem">' . h($title) . '</h1>'
        . '<p style="color:#5b6b82">' . h($msg) . '</p><p><a href="application.php">Back to your application</a></p></body>';
    exit;
}

$row = null;
$byAdmin = false;
if (isset($_GET['id']) && offer_admin_ok()) {
    $row = applicant_by_id((int) $_GET['id']);
    $byAdmin = true;
} else {
    $aid = (int) ($_SESSION['applicant_id'] ?? 0);
    $row = $aid ? applicant_by_id($aid) : null;
    if ($row && !hash_equals((string) ($_SESSION['applicant_phone'] ?? ''), (string) $row['phone'])) $row = null;
    if (!$row) { header('Location: application.php?mode=login'); exit; }
}
if (!$row) offer_stop(404, 'Applicant not found', 'There is no application with this number.');

$d = app_data($row);
if (!offer_accepted($d)) offer_stop(403, 'No offer letter yet', 'The offer letter is available once you have been selected for admission.');

if (!$byAdmin) log_activity((int) $row['id'], 'offer_letter_viewed', !empty($_GET['download']) ? 'Downloaded the offer letter' : 'Opened the offer letter');

$name = trim((string) (($d['details']['name'] ?? '') ?: $row['name']));
$program = cfg('programs')[($d['details']['program'] ?? '') ?: $row['program']]['label'] ?? '';
$date = date('d F Y', strtotime((string) ($d['result']['at'] ?? 'now')));
$ref = 'CBC/OL/' . date('Y', strtotime((string) ($d['result']['at'] ?? 'now'))) . '/' . str_pad((string) $row['id'], 5, '0', STR_PAD_LEFT);
$regFee = number_format(fee_amount('registration'));
$validTill = date('d F Y', strtotime((string) ($d['result']['at'] ?? 'now')) + 7 * 86400); // offer is valid for 1 week
$file = 'Offer-Letter-' . (preg_replace('/[^A-Za-z0-9]+/', '-', $name) ?: 'Applicant') . '.pdf';
$ver = fn($f) => @filemtime(__DIR__ . '/' . $f) ?: 0;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Offer Letter · <?= h($name) ?></title>
<link rel="icon" href="assets/images/cbc.logo.png">
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { background: #e9edf2; font-family: Arial, Helvetica, sans-serif; color: #111; }
  .bar { position: sticky; top: 0; z-index: 5; display: flex; gap: 10px; justify-content: center; align-items: center; flex-wrap: wrap;
         padding: 12px 16px; background: #07111f; color: #fff; font-size: 14px; }
  .bar button, .bar a { font: 600 14px/1 Arial, sans-serif; padding: 11px 18px; border-radius: 8px; border: 1px solid rgba(255,255,255,.35);
         background: transparent; color: #fff; cursor: pointer; text-decoration: none; }
  .bar .primary { background: #f47b20; border-color: #f47b20; }
  .bar .primary:disabled { opacity: .6; cursor: wait; }
  .wrap { padding: 24px 16px 48px; overflow-x: auto; }

  /* one A4 page: 210 × 297 mm */
  .page { position: relative; width: 210mm; height: 297mm; margin: 0 auto; background: #fff url('assets/images/letterhead/bg.png?v=<?= $ver('assets/images/letterhead/bg.png') ?>') center / 100% 100% no-repeat;
          box-shadow: 0 10px 40px rgba(7,17,31,.18); overflow: hidden; }
  .logo-cbc { position: absolute; top: 9mm; left: 18mm; width: 42mm; }
  .logo-gnc { position: absolute; top: 9mm; right: 12mm; width: 50mm; }
  .foot img { position: absolute; right: 6mm; display: block; }
  .foot .ph { top: 266mm; width: 34mm; }
  .foot .em { top: 275.5mm; width: 50mm; }
  .foot .ad { top: 285mm; width: 50mm; }

  .letter { position: absolute; top: 50mm; left: 22mm; right: 22mm; font-size: 11.5pt; line-height: 1.55; }
  .meta { display: flex; justify-content: space-between; font-size: 10.5pt; color: #333; margin-bottom: 9mm; }
  .subject { font-weight: 700; margin-bottom: 6mm; }
  .letter p { margin-bottom: 4.2mm; text-align: justify; }
  .dear { font-weight: 700; }
  .letter p.valid { border-left: 3px solid #f47b20; padding: 2mm 0 2mm 4mm; background: rgba(244,123,32,.06); }
  .sign { margin-top: 9mm; }
  .sign b { display: block; margin-top: 12mm; }

  @page { size: A4; margin: 0; }
  @media print {
    body { background: #fff; }
    .bar { display: none; }
    .wrap { padding: 0; }
    .page { box-shadow: none; margin: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
  }
</style>
</head>
<body>
  <div class="bar">
    <button type="button" class="primary" id="dl">Download PDF</button>
    <button type="button" onclick="window.print()">Print</button>
    <?php if (!$byAdmin): ?><a href="application.php">Back to application</a><?php endif; ?>
  </div>

  <div class="wrap">
    <div class="page" id="letter">
      <img class="logo-cbc" src="assets/images/cbc.logo.png" alt="Career Buddy College">
      <img class="logo-gnc" src="assets/images/letterhead/gnc-logo.jpg" alt="Guru Nanak College Dehradun">

      <div class="letter">
        <div class="meta"><span>Ref: <?= h($ref) ?></span><span>Date: <?= h($date) ?></span></div>
        <?php if ($program !== ''): ?><p class="subject">Subject: Offer of Admission — <?= h($program) ?></p><?php endif; ?>

        <p class="dear">Dear <?= h($name) ?>,</p>
        <p>We are delighted to inform you that you have been successfully selected for admission to the Career Buddy College Global Pathway Program.</p>
        <p>After careful evaluation of your application, academic credentials, and assessment process, we are pleased to offer you a seat in our program.</p>
        <p>To confirm your admission, please complete the enrollment formalities and fee payment of Rs. <?= h($regFee) ?>/-</p>
        <p class="valid"><b>Please note:</b> This offer letter is valid for one week only, until <b><?= h($validTill) ?></b>. Kindly pay your registration fee within this period, failing which your seat may be offered to another qualified student.</p>
        <p>Your journey towards international exposure, industry-ready skills, and global career opportunities begins here.</p>
        <p>We welcome you to the Career Buddy College family and look forward to supporting your academic and professional success.</p>

        <div class="sign">
          <p>Best Wishes,</p>
          <b>Admissions Office<br>Career Buddy College</b>
        </div>
      </div>

      <div class="foot">
        <img class="ph" src="assets/images/letterhead/phone.jpg" alt="+91-7300900900">
        <img class="em" src="assets/images/letterhead/email.jpg" alt="info@gnc.edu.in · www.gnc.edu.in">
        <img class="ad" src="assets/images/letterhead/address.jpg" alt="Jhajra, Chakrata Road, Dehradun, Uttarakhand 248007">
      </div>
    </div>
  </div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
(() => {
  const btn = document.getElementById('dl');
  const file = <?= json_encode($file, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  const save = async () => {
    if (!window.html2pdf) { window.print(); return; } // PDF library blocked/offline: the print dialog can "Save as PDF"
    btn.disabled = true; btn.textContent = 'Preparing PDF…';
    const page = document.getElementById('letter');
    const shadow = page.style.boxShadow; page.style.boxShadow = 'none';
    try {
      await html2pdf().set({
        margin: 0, filename: file, image: { type: 'jpeg', quality: 0.95 },
        html2canvas: { scale: 2, useCORS: true, backgroundColor: '#ffffff', scrollX: 0, scrollY: 0 },
        jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
      }).from(page).toPdf().get('pdf').then((pdf) => {
        // the page is exactly A4; sub-pixel rounding can add an empty 2nd page — drop it
        while (pdf.internal.getNumberOfPages() > 1) pdf.deletePage(pdf.internal.getNumberOfPages());
      }).save();
    } catch (e) { window.print(); }
    page.style.boxShadow = shadow;
    btn.disabled = false; btn.textContent = 'Download PDF';
  };
  btn.addEventListener('click', save);
  if (new URLSearchParams(location.search).get('download') === '1') {
    window.addEventListener('load', () => setTimeout(save, 300));
  }
})();
</script>
</body>
</html>
