<?php
require_once __DIR__ . '/login.php';

header('Content-Type: application/json; charset=UTF-8');

$tour = max(0, (int)($_GET['TOUR'] ?? 0));
if ($tour <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => '缺少賽號'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $stmt = $MYSQL->prepare('SELECT t.賽號,t.賽名,e.賽標,t.開始,t.結束,t.賽制,t.event_id FROM UI_TOURNAMENT t JOIN UI_TOURNAMENT_EVENT e ON t.event_id=e.event_id WHERE t.賽號=? LIMIT 1');
    $stmt->execute([$tour]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$current) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => '找不到賽號'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $label = trim((string)($current['賽標'] ?? ''));
    if ($label !== '') {
        $sameStmt = $MYSQL->prepare('SELECT `賽號`,`賽名`,`賽標`,`開始`,`結束`,`賽制` FROM `UI_TOURNAMENT_DETAIL` WHERE event_id=? ORDER BY `賽號` ASC');
        $sameStmt->execute([$current['event_id']]);
        $same = $sameStmt->fetchAll(PDO::FETCH_ASSOC);

        $groups = $MYSQL->query("SELECT t.event_id,e.賽標,MIN(t.賽號) AS `第一賽號` FROM UI_TOURNAMENT t JOIN UI_TOURNAMENT_EVENT e ON e.event_id=t.event_id GROUP BY t.event_id,e.賽標 ORDER BY `第一賽號` ASC")->fetchAll(PDO::FETCH_ASSOC);
        $index = null;
        foreach ($groups as $i => $group) {
            if ((int)$group['event_id'] === (int)$current['event_id']) {
                $index = $i;
                break;
            }
        }

        $previous = null;
        $next = null;
        if ($index !== null && $index > 0) {
            $previous = [
                '賽號' => (int)$groups[$index - 1]['第一賽號'],
                '賽標' => (string)$groups[$index - 1]['賽標'],
            ];
        }
        if ($index !== null && $index + 1 < count($groups)) {
            $next = [
                '賽號' => (int)$groups[$index + 1]['第一賽號'],
                '賽標' => (string)$groups[$index + 1]['賽標'],
            ];
        }
    } else {
        $same = [$current];

        $prevStmt = $MYSQL->prepare('SELECT `賽號`,`賽標` FROM `UI_TOURNAMENT_DETAIL` WHERE `賽號`<? ORDER BY `賽號` DESC LIMIT 1');
        $prevStmt->execute([$tour]);
        $previous = $prevStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $nextStmt = $MYSQL->prepare('SELECT `賽號`,`賽標` FROM `UI_TOURNAMENT_DETAIL` WHERE `賽號`>? ORDER BY `賽號` ASC LIMIT 1');
        $nextStmt->execute([$tour]);
        $next = $nextStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    foreach ($same as &$row) {
        $row['賽號'] = (int)$row['賽號'];
    }
    unset($row);

    echo json_encode([
        'ok' => true,
        'current' => $current,
        'label' => $label,
        'same' => $same,
        'previous' => $previous,
        'next' => $next,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
