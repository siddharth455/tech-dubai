<?php
declare(strict_types=1);
require __DIR__ . '/_inc.php';

if ((int) db()->query('SELECT COUNT(*) FROM admins')->fetchColumn() === 0) redirect('setup.php');
if (admin()) redirect('index.php');

$next = preg_replace('/[\r\n\x00-\x1F]+/', '', (string) ($_GET['next'] ?? $_POST['next'] ?? ''));
if (!preg_match('#^/[^/\\\\]#', $next) || parse_url($next, PHP_URL_HOST) !== null || !str_contains($next, '/admin/')) $next = 'index.php'; // only back into the admin panel

$err = '';
$username = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $username = strtolower(clean_str($_POST['username'] ?? '', 50));
    if (!rate_limit('admin-login:' . client_ip(), 10, 900) || ($username !== '' && !rate_limit('admin-login-u:' . $username, 10, 900))) {
        $err = 'Too many attempts. Please wait 15 minutes.';
    } else {
        $st = db()->prepare('SELECT * FROM admins WHERE username = ?');
        $st->execute([$username]);
        $a = $st->fetch();
        if ($a && password_verify((string) ($_POST['password'] ?? ''), $a['password_hash'])) {
            db()->prepare('DELETE FROM rate_limits WHERE k = ?')->execute(['admin-login-u:' . $username]);
            if (password_needs_rehash($a['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $a['id']]);
            }
            session_regenerate_id(true);
            $_SESSION['admin_id'] = (int) $a['id'];
            $_SESSION['admin_user'] = $a['username'];
            $_SESSION['admin_seen'] = time();
            db()->prepare('UPDATE admins SET last_login_at = NOW() WHERE id = ?')->execute([$a['id']]);
            log_activity(null, 'admin_login', $a['username'], (int) $a['id']);
            redirect($next);
        }
        $err = 'Wrong username or password.';
        log_activity(null, 'admin_login_failed', $username);
    }
}

page_start('Log in');
?>
<section class="cp-auth">
  <h1>Admissions admin</h1>
  <p class="cp-muted">Log in to see and manage applications.</p>
  <?php if ($err): ?><div class="cp-flash cp-flash--err"><?= h($err) ?></div><?php endif; ?>
  <form method="post" class="cp-form">
    <?= csrf_field() ?>
    <input type="hidden" name="next" value="<?= h($next) ?>">
    <label>Username<input name="username" value="<?= h($username) ?>" required autofocus autocomplete="username"></label>
    <label>Password<input type="password" name="password" required autocomplete="current-password"></label>
    <button class="cp-btn cp-btn--primary">Log in</button>
  </form>
</section>
<?php page_end();
