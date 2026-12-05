<?php
declare(strict_types=1);
require __DIR__ . '/_inc.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    if ($a = admin()) log_activity(null, 'admin_logout', $a['username'], (int) $a['id']);
    unset($_SESSION['admin_id'], $_SESSION['admin_seen'], $_SESSION['admin_user']);
    session_regenerate_id(true);
}
redirect('login.php');
