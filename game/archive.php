<?php
$code = $_GET['code'] ?? '';
if (!is_string($code) || !preg_match('/^[0-9]{6}$/D', $code)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../riftw/login.php';
require_once __DIR__ . '/../riftw/tournament-result.php';
$html = tournamentResultHtml($MYSQL, $code);
if ($html === null) {
    http_response_code(404);
    exit;
}
header('Content-Type: text/html; charset=UTF-8');
header('X-Renju-Archive: sql');
echo $html;
