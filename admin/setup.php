<?php
/* First-time setup: create the first admin account. Disabled once any admin exists. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';

if ((int) db()->query('SELECT COUNT(*) FROM admins')->fetchColumn() > 0) redirect('login.php');

$err = '';
$v = ['name' => '', 'username' => ''];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $v['name'] = clean_str($_POST['name'] ?? '', 100);
    $v['username'] = strtolower(clean_str($_POST['username'] ?? '', 50));
    $p1 = (string) ($_POST['password'] ?? '');
    $p2 = (string) ($_POST['password2'] ?? '');
    if (mb_strlen($v['name']) < 2) $err = 'Please enter your name.';
    elseif (!preg_match('/^[a-z0-9._@-]{3,50}$/', $v['username'])) $err = 'Username: 3–50 characters — letters, numbers, @ . _ - (an email address works).';
    elseif (strlen($p1) < 10) $err = 'Password must be at least 10 characters.';
    elseif ($p1 !== $p2) $err = 'The two passwords do not match.';
    else {
        db()->prepare('INSERT INTO admins (username, name, password_hash) VALUES (?, ?, ?)')->execute([$v['username'], $v['name'], password_hash($p1, PASSWORD_DEFAULT)]);
        $id = (int) db()->lastInsertId();
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $id;
        $_SESSION['admin_user'] = $v['username'];
        $_SESSION['admin_seen'] = time();
        log_activity(null, 'admin_created', $v['username'], $id);
        flash('Admin account created. Welcome!');
        redirect('index.php');
    }
}

page_start('Set up admin');
?>
<section class="ad-auth">
  <h1>Create the first admin account</h1>
  <p class="ad-muted">This page works only once — after an admin exists it is switched off. You can add more admins later from the Admins page.</p>
  <?php if ($err): ?><div class="ad-flash ad-flash--err"><?= h($err) ?></div><?php endif; ?>
  <form method="post" class="ad-form">
    <?= csrf_field() ?>
    <label>Your name<input name="name" value="<?= h($v['name']) ?>" required autocomplete="name"></label>
    <label>Username<input name="username" value="<?= h($v['username']) ?>" required autocomplete="username"></label>
    <label>Password <small>(at least 10 characters)</small><input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
    <label>Repeat password<input type="password" name="password2" required minlength="10" autocomplete="new-password"></label>
    <button class="ad-btn ad-btn--primary">Create admin</button>
  </form>
</section>
<?php page_end();
