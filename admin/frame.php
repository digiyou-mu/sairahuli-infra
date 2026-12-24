<?php
/** The page as shown inside the visual editor (scripts removed, editable parts marked). */
declare(strict_types=1);
require dirname(__DIR__) . '/inc/bootstrap.php';
require dirname(__DIR__) . '/inc/auth.php';
require dirname(__DIR__) . '/inc/html.php';
require_login();
header_remove('X-Frame-Options');
header('X-Frame-Options: SAMEORIGIN');
header("Content-Security-Policy: script-src 'self'; frame-ancestors 'self'");
$page = (string)($_GET['page'] ?? '');
if (!valid_page($page)) { http_response_code(404); exit('Unknown page'); }
echo render_editor_frame($page);
