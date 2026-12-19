<?php
declare(strict_types=1);
require_once __DIR__.'/db.php';

$id = $_GET['id'] ?? '';
if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
    http_response_code(404);
    exit;
}
try {
    $db = connectDatabase('renjuorg_587');
    $query = $db->prepare('SELECT filename,total_size FROM SITE_DOWNLOAD_FILE WHERE id=? AND received=total_size');
    $query->execute([$id]);
    $file = $query->fetch(PDO::FETCH_ASSOC);
    if (!$file) {
        http_response_code(404);
        exit;
    }
    $name = $file['filename'];
    $fallback = 'download.'.pathinfo($name, PATHINFO_EXTENSION);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="'.$fallback.'"; filename*=UTF-8\'\''.rawurlencode($name));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: sandbox; default-src 'none'");
    header('Content-Length: '.$file['total_size']);
    if ($_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
    $parts = $db->prepare('SELECT payload FROM SITE_DOWNLOAD_PART WHERE file_id=? ORDER BY byte_offset');
    $parts->execute([$id]);
    while (($bytes = $parts->fetchColumn()) !== false) {
        echo $bytes;
        flush();
        if (connection_aborted()) break;
    }
    $parts->closeCursor();
} catch (Throwable $e) {
    error_log('Download file: '.$e->getMessage());
    if (!headers_sent()) {
        header_remove('Content-Length');
        header_remove('Content-Disposition');
        http_response_code(500);
    }
}
