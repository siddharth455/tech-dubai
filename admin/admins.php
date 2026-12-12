<?php
/* Admin accounts: add admins / sub users, change roles, change your password, remove accounts.
   Sub users only see "Change your password" here. */
declare(strict_types=1);
require __DIR__ . '/_inc.php';
$me = require_admin();
$manage = admin_can($me, 'admins');

/** number of full admins (there must always be at least one) */
$fullAdmins = fn() => (int) db()->query("SELECT COUNT(*) FROM admins WHERE role = 'admin'")->fetchColumn();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    $do = (string) ($_POST['do'] ?? '');
    if ($do !== 'password' && !$manage) { flash('Only a full admin can manage accounts.', 'err'); redirect('admins.php'); }

    if ($do === 'add') {
        $name = clean_str($_POST['name'] ?? '', 100);
        $user = strtolower(clean_str($_POST['username'] ?? '', 50));
        $pass = (string) ($_POST['password'] ?? '');
        $role = (string) ($_POST['role'] ?? '');
        if (mb_strlen($name) < 2 || !preg_match('/^[a-z0-9._@-]{3,50}$/', $user)) flash('Enter a name and a username (3–50 characters: letters, numbers, @ . _ - — an email address works).', 'err');
        elseif (!isset(ADMIN_ROLES[$role])) flash('Choose a role.', 'err');
        elseif (strlen($pass) < 10) flash('Password must be at least 10 characters.', 'err');
        else {
            try {
                db()->prepare('INSERT INTO admins (username, name, role, password_hash) VALUES (?, ?, ?, ?)')->execute([$user, $name, $role, password_hash($pass, PASSWORD_DEFAULT)]);
                log_activity(null, 'admin_added', $user . ' (' . role_label($role) . ')', (int) $me['id']);
                flash(role_label($role) . " “{$user}” added.");
            } catch (PDOException $e) {
                flash($e->getCode() === '23000' ? 'That username is taken.' : 'Could not add the account.', 'err');
            }
        }
    } elseif ($do === 'role') {
        $rid = (int) ($_POST['admin'] ?? 0);
        $role = (string) ($_POST['role'] ?? '');
        $st = db()->prepare('SELECT username, role FROM admins WHERE id = ?');
        $st->execute([$rid]);
        $target = $st->fetch();
        if (!$target || !isset(ADMIN_ROLES[$role])) flash('Choose a role.', 'err');
        elseif ($rid === (int) $me['id']) flash('You cannot change your own role.', 'err');
        elseif ($target['role'] === 'admin' && $role !== 'admin' && $fullAdmins() <= 1) flash('There must always be at least one full admin.', 'err');
        else {
            db()->prepare('UPDATE admins SET role = ? WHERE id = ?')->execute([$role, $rid]);
            log_activity(null, 'admin_role_changed', $target['username'] . ': ' . role_label($target['role']) . ' → ' . role_label($role), (int) $me['id']);
            flash("“{$target['username']}” is now a " . role_label($role) . '.');
        }
    } elseif ($do === 'password') {
        $st = db()->prepare('SELECT password_hash FROM admins WHERE id = ?');
        $st->execute([$me['id']]);
        $new = (string) ($_POST['new'] ?? '');
        if (!password_verify((string) ($_POST['current'] ?? ''), (string) $st->fetchColumn())) flash('Your current password is wrong.', 'err');
        elseif (strlen($new) < 10 || trim($new) === '') flash('New password must be at least 10 characters.', 'err');
        elseif ($new !== ($_POST['new2'] ?? '')) flash('The new passwords do not match.', 'err');
        else {
            db()->prepare('UPDATE admins SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), $me['id']]);
            session_regenerate_id(true);
            log_activity(null, 'admin_password_changed', $me['username'], (int) $me['id']);
            flash('Password changed.');
        }
    } elseif ($do === 'remove') {
        $rid = (int) ($_POST['admin'] ?? 0);
        $st = db()->prepare('SELECT role FROM admins WHERE id = ?');
        $st->execute([$rid]);
        $role = $st->fetchColumn();
        if ($rid === (int) $me['id']) flash('You cannot remove yourself.', 'err');
        elseif ($role === 'admin' && $fullAdmins() <= 1) flash('There must always be at least one full admin.', 'err');
        else {
            db()->prepare('DELETE FROM admins WHERE id = ?')->execute([$rid]);
            log_activity(null, 'admin_removed', "#$rid", (int) $me['id']);
            flash('Account removed.');
        }
    }
    redirect('admins.php');
}

$admins = $manage ? db()->query('SELECT id, username, name, role, created_at, last_login_at FROM admins ORDER BY role, id')->fetchAll() : [];
page_start($manage ? 'Admins' : 'My account', $me);
?>
<h1><?= $manage ? 'Admins &amp; sub users' : 'My account' ?></h1>
<div class="cp-grid">
  <?php if ($manage): ?>
  <div class="cp-col">
    <section class="cp-card"><h2>Accounts</h2>
      <table class="cp-table"><thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Last login</th><th></th></tr></thead><tbody>
      <?php foreach ($admins as $a): $self = (int) $a['id'] === (int) $me['id']; ?>
        <tr><td><?= h($a['name']) ?></td><td><?= h($a['username']) ?></td>
          <td><?php if ($self): ?><span class="cp-pill <?= $a['role'] === 'admin' ? 'cp-pill--ok' : '' ?>"><?= h(role_label($a['role'])) ?></span><?php else: ?>
            <form method="post" class="cp-inline" style="margin:0"><?= csrf_field() ?><input type="hidden" name="do" value="role"><input type="hidden" name="admin" value="<?= (int) $a['id'] ?>">
              <select name="role" aria-label="Role for <?= h($a['username']) ?>" onchange="this.form.submit()">
                <?php foreach (ADMIN_ROLES as $k => $r): ?><option value="<?= h($k) ?>" <?= $a['role'] === $k ? 'selected' : '' ?>><?= h($r['label']) ?></option><?php endforeach; ?>
              </select></form><?php endif; ?></td>
          <td><?= h(dt($a['last_login_at'])) ?></td>
          <td><?php if (!$self): ?><form method="post" onsubmit="return confirm('Remove this account?')"><?= csrf_field() ?><input type="hidden" name="do" value="remove"><input type="hidden" name="admin" value="<?= (int) $a['id'] ?>"><button class="cp-btn cp-btn--small">Remove</button></form><?php else: ?><small>You</small><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    </section>
    <section class="cp-card"><h2>Add an account</h2>
      <form method="post" class="cp-form"><?= csrf_field() ?><input type="hidden" name="do" value="add">
        <label>Name<input name="name" required></label>
        <label>Username<input name="username" required autocomplete="off"></label>
        <label>Role<select name="role" required>
          <?php foreach (ADMIN_ROLES as $k => $r): ?><option value="<?= h($k) ?>" <?= $k === 'sub' ? 'selected' : '' ?>><?= h($r['label']) ?> — <?= h($r['desc']) ?></option><?php endforeach; ?>
        </select></label>
        <label>Password <small>(at least 10 characters — share it with them privately)</small><input type="password" name="password" required minlength="10" autocomplete="new-password"></label>
        <button class="cp-btn cp-btn--primary">Add account</button></form>
    </section>
  </div>
  <?php endif; ?>
  <aside class="cp-col cp-col--side">
    <section class="cp-card"><h2>Change your password</h2>
      <p class="cp-muted">Signed in as <b><?= h($me['username']) ?></b> · <?= h(role_label($me['role'] ?? 'admin')) ?></p>
      <form method="post" class="cp-form"><?= csrf_field() ?><input type="hidden" name="do" value="password">
        <label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
        <label>New password<input type="password" name="new" required minlength="10" autocomplete="new-password"></label>
        <label>Repeat new password<input type="password" name="new2" required minlength="10" autocomplete="new-password"></label>
        <button class="cp-btn cp-btn--primary">Change password</button></form>
    </section>
    <?php if ($manage): ?>
    <section class="cp-card"><h2>Roles</h2>
      <ul class="cp-list">
        <?php foreach (ADMIN_ROLES as $r): ?><li><b><?= h($r['label']) ?></b> — <?= h($r['desc']) ?></li><?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </aside>
</div>
<?php page_end();
