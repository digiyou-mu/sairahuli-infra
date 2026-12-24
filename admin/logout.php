<?php
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
admin_headers();
start_session();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    audit('logout');
    $_SESSION = [];
    session_regenerate_id(true);
    session_destroy();
}
header('Location: login.php?out=1');
