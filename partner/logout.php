<?php
declare(strict_types=1);
require __DIR__ . '/_inc.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    csrf_check();
    unset($_SESSION['partner_id'], $_SESSION['partner_code'], $_SESSION['partner_seen']);
    session_regenerate_id(true);
}
redirect('login.php');
