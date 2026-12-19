<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    require_once __DIR__.'/db.php';
    require_once __DIR__.'/rank/resource-data.php';
    echo json_encode(['groups'=>publicResourceGroups(connectDatabase('renjuorg_587'))], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Downloads: '.$e->getMessage());
    http_response_code(500);
    echo '{}';
}
