<?php
declare(strict_types=1);
require __DIR__ . '/_inc.php';

if (partner()) redirect('index.php');

$err = '';
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $email = strtolower(clean_str($_POST['email'] ?? '', 150));
    if (!rate_limit('partner-login:' . client_ip(), 10, 900) || ($email !== '' && !rate_limit('partner-login-u:' . sha1($email), 10, 900))) {
        $err = 'Too many attempts. Please wait 15 minutes.';
    } else {
        $st = db()->prepare('SELECT * FROM influencers WHERE email = ?');
        $st->execute([$email]);
        $p = $st->fetch();
        if ($p && password_verify((string) ($_POST['password'] ?? ''), $p['password_hash'])) {
            if (!$p['active']) {
                $err = 'Your partner account is paused. Please contact the Career Buddy College+ team.';
            } else {
                db()->prepare('DELETE FROM rate_limits WHERE k = ?')->execute(['partner-login-u:' . sha1($email)]);
                if (password_needs_rehash($p['password_hash'], PASSWORD_DEFAULT)) {
                    db()->prepare('UPDATE influencers SET password_hash = ? WHERE id = ?')->execute([password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $p['id']]);
                }
                session_regenerate_id(true);
                $_SESSION['partner_id'] = (int) $p['id'];
                $_SESSION['partner_code'] = $p['code'];
                $_SESSION['partner_seen'] = time();
                db()->prepare('UPDATE influencers SET last_login_at = NOW() WHERE id = ?')->execute([$p['id']]);
                redirect('index.php');
            }
        } else {
            $err = 'Wrong email or password.';
        }
    }
}

partner_page_start('Partner login');
?>
<section class="cp-auth">
  <h1>Partner login</h1>
  <p class="cp-muted">For Career Buddy College+ consultants and partners. Log in to get your referral link and see the students who joined through it.</p>
  <?php if ($err): ?><div class="cp-flash cp-flash--err"><?= h($err) ?></div><?php endif; ?>
  <form method="post" class="cp-form">
    <?= csrf_field() ?>
    <label>Email<input type="email" name="email" value="<?= h($email) ?>" required autofocus autocomplete="username"></label>
    <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
    <button class="cp-btn cp-btn--primary">Log in</button>
  </form>
  <p class="cp-muted" style="margin-top:16px;font-size:.84rem">Don't have an account or forgot your password? Contact the Career Buddy College+ admissions team.</p>
</section>
<?php partner_page_end();
