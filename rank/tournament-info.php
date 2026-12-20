<?php
function tournamentEvent(PDO $db, int $id): array
{
    $stmt = $db->prepare('SELECT event_id, 賽標, 比賽資訊 FROM UI_TOURNAMENT_EVENT WHERE event_id=?');
    $stmt->execute([$id]);
    $event = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$event) throw new RuntimeException('請選擇有效的賽事。');
    return $event;
}

function eventInfoHtml(string $input): ?string
{
    $input = trim(str_replace(["\r\n", "\r"], "\n", $input));
    if ($input === '') return null;
    $html = siteContentSanitizeHtml($input);
    if (trim($html) === '') throw new RuntimeException('比賽資訊沒有可顯示的內容。');
    return $html;
}

// 舊版回復時仍可讀取賽標與第一組的資訊。正式讀取一律以賽事主表為準。
function syncEventLegacy(PDO $db, int $id): void
{
    $event = tournamentEvent($db, $id);
    $first = $db->prepare('SELECT MIN(賽號) FROM UI_TOURNAMENT WHERE event_id=?');
    $first->execute([$id]);
    $db->prepare('UPDATE UI_TOURNAMENT SET 賽標=?, 比賽資訊=CASE WHEN 賽號=? THEN ? ELSE NULL END WHERE event_id=?')
        ->execute([$event['賽標'], $first->fetchColumn(), $event['比賽資訊'], $id]);
}

function loadTournamentInfo(PDO $db, array &$rows): void
{
    if (!$rows) return;
    $ids = array_unique(array_column($rows, 'event_id'));
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT event_id, 比賽資訊 FROM UI_TOURNAMENT_EVENT WHERE event_id IN ($in)");
    $stmt->execute(array_values($ids));
    $shared = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($rows as &$row) {
        $row['比賽資訊'] = $shared[$row['event_id']] ?? null;
    }
}

function tournamentInfoChange(PDO $db, array $fields, array $original, bool $delete): array
{
    $oldId = null;
    if ($original) {
        $stmt = $db->prepare('SELECT event_id FROM UI_TOURNAMENT WHERE 賽號=?');
        $stmt->execute([$original['賽號']]);
        $oldId = (int)$stmt->fetchColumn();
        if (!$oldId || $oldId !== (int)($original['event_id'] ?? 0)) {
            throw new RuntimeException('所屬賽事已變更，請重新載入。');
        }
    }
    if ($delete) return ['old'=>$oldId, 'event'=>null, 'changed'=>false];
    $event = tournamentEvent($db, (int)($fields['event_id'] ?? 0));
    $input = trim(str_replace(["\r\n", "\r"], "\n", (string)($fields['比賽資訊'] ?? '')));
    $changed = $original ? array_key_exists('比賽資訊', $fields) && hash('sha256', $input) !== ($original['infoHash'] ?? '') : $input !== '';
    if ($changed && $oldId && $oldId !== (int)$event['event_id']) {
        throw new RuntimeException('請先儲存組別移動，再修改新賽事的共用資訊。');
    }
    if ($changed && !$original && trim((string)$event['比賽資訊']) !== '') {
        throw new RuntimeException('該賽事已有共用資訊。新增組別請留空，或至賽事管理修改。');
    }
    if ($changed && $original && hash('sha256', trim((string)$event['比賽資訊'])) !== ($original['infoHash'] ?? '')) {
        throw new RuntimeException('比賽資訊已更新，請重新載入。');
    }
    return ['old'=>$oldId, 'event'=>$event, 'changed'=>$changed, 'html'=>$changed ? eventInfoHtml($input) : null];
}

function saveTournamentInfo(PDO $db, array $change): void
{
    $event = $change['event'];
    $id = $event ? (int)$event['event_id'] : null;
    if ($change['changed']) {
        $stmt = $db->prepare('UPDATE UI_TOURNAMENT_EVENT SET 比賽資訊=? WHERE event_id=? AND 比賽資訊 <=> ?');
        $stmt->execute([$change['html'], $id, $event['比賽資訊']]);
        if (!$stmt->rowCount() && tournamentEvent($db, $id)['比賽資訊'] !== $change['html']) {
            throw new RuntimeException('共用資訊已被更新，組別變更已取消。請重新核對。');
        }
    }
    if ($change['old'] && $change['old'] !== $id) syncEventLegacy($db, $change['old']);
    if ($id && ($change['changed'] || $id !== $change['old'])) syncEventLegacy($db, $id);
}
