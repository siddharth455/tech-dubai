<?php
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_partner();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $new = (string) ($_POST['new'] ?? '');
    if (!password_verify((string) ($_POST['current'] ?? ''), $me['password_hash'])) flash('Your current password is wrong.', 'err');
    elseif (strlen($new) < 8 || !preg_match('/[A-Za-z]/', $new) || !preg_match('/[0-9]/', $new)) flash('New password: at least 8 characters with letters and numbers.', 'err');
    elseif ($new !== ($_POST['new2'] ?? '')) flash('The new passwords do not match.', 'err');
    else {
        db()->prepare('UPDATE influencers SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
        flash('Password changed.');
    }
    redirect('account.php');
}

partner_page_start('Account', $me);
?>
<div class="ad-pagehead"><div><h1>Account</h1><p class="ad-muted">Your partner details. To change your name, email or phone, contact the Career Buddy College+ team.</p></div></div>
<div class="ad-grid">
  <div class="ad-col">
    <section class="ad-card"><h2>Your details</h2>
      <dl class="ad-kv">
        <div><dt>Name</dt><dd><?= h($me['name']) ?></dd></div>
        <div><dt>Email (login)</dt><dd><?= h($me['email']) ?></dd></div>
        <div><dt>Phone</dt><dd><?= h($me['phone'] ?: '—') ?></dd></div>
        <div><dt>Platform</dt><dd><?= h(trim($me['platform'] . ' ' . $me['handle']) ?: '—') ?></dd></div>
        <div><dt>Referral code</dt><dd><b class="pt-code"><?= h($me['code']) ?></b></dd></div>
        <div><dt>Partner since</dt><dd><?= h(dt($me['created_at'], 'd M Y')) ?></dd></div>
      </dl>
    </section>
  </div>
  <aside class="ad-col ad-col--side">
    <section class="ad-card"><h2>Change password</h2>
      <form method="post" class="ad-form"><?= csrf_field() ?>
        <label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
        <label>New password<input type="password" name="new" required minlength="8" autocomplete="new-password"></label>
        <label>Repeat new password<input type="password" name="new2" required minlength="8" autocomplete="new-password"></label>
        <button class="ad-btn ad-btn--primary">Change password</button></form>
    </section>
  </aside>
</div>
<?php partner_page_end();
