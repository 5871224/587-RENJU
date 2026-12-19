<?php
// 同賽標只保存一份，列表分頁時也要能看到其他頁組別填寫的資訊。
function loadTournamentInfo(PDO $db, array &$rows): void
{
    if (!$rows) return;
    $labels = array_unique(array_column($rows, '賽標'));
    $in = implode(',', array_fill(0, count($labels), '?'));
    $stmt = $db->prepare("SELECT 賽標, 比賽資訊 FROM TOURNAMENT
        WHERE 賽標 IN ($in) AND TRIM(比賽資訊) <> '' ORDER BY 賽號 DESC");
    $stmt->execute(array_values($labels));
    $shared = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($rows as &$row) {
        $row['比賽資訊'] = $shared[$row['賽標']] ?? null;
    }
}

function tournamentInfoChange(PDO $db, array $fields, array $original): array
{
    $before = null;
    if ($original) {
        $stmt = $db->prepare('SELECT 賽號, 賽標, 比賽資訊 FROM TOURNAMENT WHERE 賽號=?');
        $stmt->execute([$original['賽號']]);
        $before = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$before) throw new RuntimeException('找不到要修改的比賽。');
    }
    $label = (string)($fields['賽標'] ?? $before['賽標'] ?? '');
    $moving = $before && rtrim($label, ' ') !== rtrim($before['賽標'], ' ');
    if ($moving && $before['比賽資訊'] !== null) {
        // 唯一組別改名且目標賽標不存在時，讓資訊跟著該筆資料改名。
        $others = $db->prepare('SELECT 1 FROM TOURNAMENT WHERE 賽標 IN (?, ?) AND 賽號<>? LIMIT 1');
        $others->execute([$before['賽標'], $label, $before['賽號']]);
        if (!$others->fetchColumn()) $moving = false;
    }
    $info = trim(str_replace(["\r\n", "\r"], "\n", (string)($fields['比賽資訊'] ?? '')));
    $changed = $original ? array_key_exists('比賽資訊', $fields) && hash('sha256', $info) !== ($original['infoHash'] ?? '') : $info !== '';
    if ($changed && trim($label) === '') throw new RuntimeException('請先填寫賽標。');
    if ($changed && $original) {
        $rows = [$before];
        loadTournamentInfo($db, $rows);
        if (hash('sha256', trim((string)$rows[0]['比賽資訊'])) !== ($original['infoHash'] ?? '')) {
            throw new RuntimeException('同賽標的比賽資訊已更新，請重新載入後再編輯。');
        }
    }
    if ($changed && $info !== '') {
        $info = siteContentSanitizeHtml($info);
        if (trim($info) === '') throw new RuntimeException('比賽資訊沒有可顯示的內容。');
    }
    return ['departed' => $moving || !$fields ? $before : null, 'changed' => $changed,
        'label' => $label, 'info' => $info === '' ? null : $info];
}

function saveTournamentInfo(PDO $db, array $change): void
{
    $departed = $change['departed'];
    $writes = [];
    // 資訊所在組別移走或刪除時，交給原賽標的另一組。
    if ($departed && $departed['比賽資訊'] !== null) {
        $writes[] = [$departed['賽標'], $departed['比賽資訊']];
    }
    if ($change['changed']) $writes[] = [$change['label'], $change['info']];
    foreach ($writes as [$label, $info]) {
        $owner = $db->prepare('SELECT 賽號 FROM TOURNAMENT WHERE 賽標=?
            ORDER BY (比賽資訊 IS NOT NULL) DESC, 賽號 LIMIT 1');
        $owner->execute([$label]);
        $id = $owner->fetchColumn();
        if ($id === false) continue;
        $db->prepare('UPDATE TOURNAMENT SET 比賽資訊=? WHERE 賽號=? AND 賽標=?')->execute([$info, $id, $label]);
    }
}
