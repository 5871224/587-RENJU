<?php
declare(strict_types=1);

require_once __DIR__ . '/login.php';
require_once __DIR__ . '/swiss-lib.php';

/**
 * Sched -> Renju Rank 匯入。來源永遠唯讀；只有最後確認會寫入排名資料庫。
 * 不在這裡計算等級分，也不修改 Sched 的對局。
 */
function sriH($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function sriQ(string $name): string {
    $tick = chr(96);
    return $tick . str_replace($tick, $tick . $tick, $name) . $tick;
}
function sriSourceAvailable(PDO $pdo, string $prefix): bool {
    try {
        foreach (['tournaments' => 'system_type', 'players' => 'draw_no', 'pairings' => 'first_move', 'events' => 'event_date'] as $table => $column) {
            $pdo->query('SELECT ' . $column . ' FROM ' . $prefix . $table . ' LIMIT 0');
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}
/** 優先同庫，接著同伺服器的 Sched schema，最後才用 Sched 現有的伺服器設定。 */
function sriSource(PDO $rank): array {
    if (sriSourceAvailable($rank, '')) return [$rank, '', (string)$rank->query('SELECT DATABASE()')->fetchColumn()];
    $prefix = sriQ('renjuorg_Sched') . '.';
    if (sriSourceAvailable($rank, $prefix)) return [$rank, $prefix, 'renjuorg_Sched'];

    $file = dirname(__DIR__) . '/Sched/api/config.php';
    if (is_file($file)) {
        $settings = require $file;
        $db = $settings['db'] ?? [];
        if (is_array($db) && !empty($db['host']) && !empty($db['dbname']) && !empty($db['user'])) {
            try {
                $pdo = new PDO(
                    'mysql:host=' . $db['host'] . ';dbname=' . $db['dbname'] . ';charset=utf8mb4',
                    (string)$db['user'],
                    (string)($db['pass'] ?? ''),
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
                );
                if (sriSourceAvailable($pdo, '')) return [$pdo, '', (string)$db['dbname']];
            } catch (Throwable $e) {
                // 不在網頁洩漏資料庫設定或帳號資訊。
            }
        }
    }
    throw new RuntimeException('無法讀取 Sched 資料表。請確認排名系統可讀取 tournaments、players、pairings、events，或授予 renjuorg_Sched 的 SELECT 權限。');
}
function sriLoad(PDO $db, string $prefix, int $id): array {
    $stmt = $db->prepare(
        'SELECT t.*, e.name AS event_name, e.event_date AS event_start, e.end_date AS event_end ' .
        'FROM ' . $prefix . 'tournaments t LEFT JOIN ' . $prefix . 'events e ON e.id=t.event_id WHERE t.id=? LIMIT 1'
    );
    $stmt->execute([$id]);
    $tour = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$tour) throw new RuntimeException('Sched 找不到比賽編號 ' . $id . '。');
    $stmt = $db->prepare('SELECT id,tournament_id,draw_no,name,rank_name,country,withdrawn FROM ' . $prefix . 'players WHERE tournament_id=? ORDER BY draw_no,id');
    $stmt->execute([$id]);
    $players = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt = $db->prepare('SELECT id,tournament_id,round_no,player_a_id,player_b_id,first_move,memo,score_a,score_b FROM ' . $prefix . 'pairings WHERE tournament_id=? ORDER BY round_no,id');
    $stmt->execute([$id]);
    $games = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return ['tournament' => $tour, 'players' => $players, 'pairings' => $games];
}
function sriFingerprint(array $snapshot): string {
    return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
}
function sriName(string $value): string {
    $value = preg_replace('/[\x{3000}\s]+/u', ' ', trim($value)) ?? trim($value);
    return mb_strtolower($value, 'UTF-8');
}
function sriRankPlayers(PDO $db): array {
    return $db->query('SELECT ' . sriQ('代號') . ',' . sriQ('姓名') . ' FROM ' . sriQ('UI_PLAYER') . ' ORDER BY ' . sriQ('代號'))->fetchAll(PDO::FETCH_ASSOC);
}
function sriAutoMatch(array $sourcePlayers, array $rankPlayers): array {
    $byName = [];
    foreach ($rankPlayers as $rank) {
        $byName[sriName((string)$rank['姓名'])][] = $rank;
    }
    $matches = [];
    foreach ($sourcePlayers as $source) {
        $candidates = $byName[sriName((string)$source['name'])] ?? [];
        $matches[(int)$source['id']] = [
            'candidates' => $candidates,
            'auto' => count($candidates) === 1 ? (int)$candidates[0]['代號'] : 0,
        ];
    }
    return $matches;
}
function sriGames(array $snapshot): array {
    $tour = $snapshot['tournament'];
    $win = (float)$tour['win_point'];
    if ($win <= 0) throw new RuntimeException('Sched 獲勝得分不正確。');
    $players = array_fill_keys(array_map('intval', array_column($snapshot['players'], 'id')), true);
    $rows = []; $errors = []; $warnings = [];
    foreach ($snapshot['pairings'] as $pair) {
        $pid = (int)$pair['id'];
        $round = (int)$pair['round_no'];
        $a = (int)$pair['player_a_id'];
        $b = $pair['player_b_id'] === null ? 0 : (int)$pair['player_b_id'];
        $memo = trim((string)($pair['memo'] ?? ''));
        $sa = $pair['score_a'] === null ? null : (float)$pair['score_a'];
        $sb = $pair['score_b'] === null ? null : (float)$pair['score_b'];
        if ($round < 1 || !isset($players[$a]) || ($b > 0 && !isset($players[$b]))) {
            $errors[] = '對局 #' . $pid . ' 的輪次或棋士資料不完整。';
            continue;
        }
        if ($b === 0) {
            if ($memo === '棄賽' && ($sa === null || abs($sa) < 0.0001)) {
                $warnings[] = '第 ' . $round . ' 輪的棄賽占位列不匯入 GAME。';
                continue;
            }
            if ($memo !== '輪空' || $sa === null || $sa < 0 || $sa > $win) {
                $errors[] = '第 ' . $round . ' 輪，棋士 #' . $a . ' 的無對手紀錄無法轉換。';
                continue;
            }
            $rows[] = ['round' => $round, 'a' => 0, 'b' => $a,
                'result' => round(2 - 2 * $sa / $win, 4), 'memo' => '輪空', 'source' => $pid];
            continue;
        }
        if ($a === $b || !in_array($pair['first_move'], ['A', 'B'], true)) {
            $errors[] = '第 ' . $round . ' 輪對局 #' . $pid . ' 先後手或棋士設定錯誤。';
            continue;
        }
        if ($sa === null || $sb === null) {
            $errors[] = '第 ' . $round . ' 輪對局 #' . $pid . ' 尚未完成計分。';
            continue;
        }
        if ($sa < 0 || $sb < 0 || abs($sa + $sb - $win) > 0.001) {
            $errors[] = '第 ' . $round . ' 輪對局 #' . $pid . ' 不是一般勝負和（可能為雙敗），不可直接轉入 GAME。';
            continue;
        }
        if ($memo !== '') $warnings[] = '第 ' . $round . ' 輪對局 #' . $pid . ' 有備註「' . $memo . '」，按實際得分匯入。';
        $firstA = $pair['first_move'] === 'A';
        $rows[] = ['round' => $round, 'a' => $firstA ? $a : $b, 'b' => $firstA ? $b : $a,
            'result' => round(2 * ($firstA ? $sa : $sb) / $win, 4), 'memo' => '', 'source' => $pid];
    }
    if (!$rows) $errors[] = '沒有可匯入的已完成對局。';
    return [$rows, $errors, $warnings];
}
/**
 * 只以 TOURNAMENT.戰績表 作為 Sched 編號對應來源。
 * 兩場排名比賽使用相同 Sched 編號時停止，避免誤刪錯誤賽號的 GAME。
 */
function sriExisting(PDO $db, int $id): ?array {
    $stmt = $db->prepare(
        'SELECT ' . sriQ('賽號') . ' AS rank_tournament_id, ' . sriQ('戰績表') .
        ' FROM ' . sriQ('UI_TOURNAMENT') .
        ' WHERE TRIM(CAST(' . sriQ('戰績表') . ' AS CHAR))=?' .
        ' ORDER BY ' . sriQ('賽號') . ' LIMIT 2'
    );
    $stmt->execute([(string)$id]);
    $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($matches) > 1) {
        throw new RuntimeException('Sched 比賽 #' . $id . ' 對應多個排名賽號，請先修正 TOURNAMENT.戰績表。');
    }
    return $matches[0] ?? null;
}
function sriInsert(PDO $db, string $table, array $values): void {
    // 與 rank 現有資料維護共用的 SHOW COLUMNS 自適應 INSERT，不修改既有 schema。
    swissInsertAdaptive($db, $table, $values);
}
function sriValidateMap(array $sourcePlayers, array $rankPlayers, array $map): array {
    $rankById = [];
    foreach ($rankPlayers as $rank) $rankById[(int)$rank['代號']] = (string)$rank['姓名'];
    $result = []; $used = [];
    foreach ($sourcePlayers as $source) {
        $sid = (int)$source['id'];
        $rid = filter_var($map[$sid] ?? null, FILTER_VALIDATE_INT);
        if (!$rid || !isset($rankById[$rid])) {
            throw new RuntimeException('請先確認「' . $source['name'] . '」的棋士代號，未建立的棋士請先新增。');
        }
        if (isset($used[$rid])) throw new RuntimeException('兩名 Sched 棋士不可對應同一位排名棋士：' . $rankById[$rid]);
        $used[$rid] = true; $result[$sid] = $rid;
    }
    return $result;
}
function sriDate(string $value): bool {
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $dt !== false && $dt->format('Y-m-d') === $value;
}

function sriGameKey(int $round, int $p1, int $p2): string {
    if ($p1 === 0) return 'special:' . $round . ':' . $p2;
    return 'game:' . $round . ':' . $p1 . ':' . $p2;
}
/** 重匯採完整取代，所以只檢查來源本身不可出現重複對局／輪空。 */
function sriValidateImportedGames(array $games, array $map): void {
    $seen = [];
    foreach ($games as $game) {
        $round = (int)$game['round'];
        $p1 = $game['a'] ? (int)$map[$game['a']] : 0;
        $p2 = (int)$map[$game['b']];
        $key = sriGameKey($round, $p1, $p2);
        if (isset($seen[$key])) {
            throw new RuntimeException('Sched 第 ' . $round . ' 輪有重複的相同對局／輪空，請先修正來源資料。');
        }
        $seen[$key] = true;
    }
}
function sriFindTournaments(PDO $db, string $name, string $date): array {
    $name = trim($name);
    $date = trim($date);
    if ($name === '' && $date === '') return [];
    if (mb_strlen($name, 'UTF-8') > 120) throw new RuntimeException('搜尋名稱最多 120 字。');
    if ($date !== '' && !sriDate($date)) throw new RuntimeException('日期格式不正確。');
    $sql = 'SELECT T.' . sriQ('賽號') . ', T.' . sriQ('賽名') .
        ', T.' . sriQ('開始') . ', T.' . sriQ('結束') .
        ', T.' . sriQ('賽制') . ', T.' . sriQ('等級') .
        ', (SELECT COUNT(*) FROM ' . sriQ('UI_GAME') . ' G WHERE G.' . sriQ('比賽') . '=T.' . sriQ('賽號') . ') AS game_count' .
        ' FROM ' . sriQ('UI_TOURNAMENT') . ' T WHERE 1=1';
    $args = [];
    if ($name !== '') {
        $sql .= ' AND (T.' . sriQ('賽名') . ' LIKE ? OR CAST(T.' . sriQ('賽號') . ' AS CHAR)=?)';
        $args[] = '%' . $name . '%';
        $args[] = $name;
    }
    if ($date !== '') {
        $sql .= ' AND ((T.' . sriQ('開始') . '<=? AND T.' . sriQ('結束') . '>=?)' .
            ' OR T.' . sriQ('開始') . '=? OR T.' . sriQ('結束') . '=?)';
        array_push($args, $date, $date, $date, $date);
    }
    $sql .= ' ORDER BY T.' . sriQ('開始') . ' DESC, T.' . sriQ('賽號') . ' DESC LIMIT 80';
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 規則／賽制建議值來自目前 TOURNAMENT，允許使用者輸入清單以外的新值。
 */
function sriTournamentOptions(PDO $db, string $column): array {
    if (!in_array($column, ['規則', '賽制'], true)) throw new InvalidArgumentException('不允許的選項欄位。');
    $meta = swissTableColumns($db, 'TOURNAMENT');
    if (!isset($meta[$column])) throw new RuntimeException('TOURNAMENT 缺少「' . $column . '」欄位。');
    $col = sriQ($column);
    $stmt = $db->query('SELECT DISTINCT TRIM(' . $col . ') AS value FROM ' . sriQ('UI_TOURNAMENT') .
        ' WHERE ' . $col . ' IS NOT NULL AND TRIM(' . $col . ')<>'. "''" .
        ' ORDER BY value');
    return array_values(array_filter(array_map(
        static fn($row) => (string)$row['value'],
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    ), static fn($value) => $value !== ''));
}
/** 防止欄位長度被 MySQL 截斷；同時避免以補丁欄位造成默默漏存。 */
function sriCheckTournamentColumns(PDO $db, array $values): void {
    $columns = swissTableColumns($db, 'TOURNAMENT');
    foreach ($values as $name => $value) {
        if (!isset($columns[$name])) throw new RuntimeException('TOURNAMENT 缺少「' . $name . '」欄位，無法完整匯入。');
        if (preg_match('/^(?:var)?char\((\d+)\)/i', (string)$columns[$name]['Type'], $matches) &&
            mb_strlen((string)$value, 'UTF-8') > (int)$matches[1]) {
            throw new RuntimeException('「' . $name . '」超過資料庫欄位可儲存的 ' . $matches[1] . ' 個字。');
        }
    }
}
/**
 * 同一來源可以重複匯入：以 TOURNAMENT.戰績表 定位，刪除該賽號全部 GAME 後重建。
 * GAME / TOURNAMENT 是 MyISAM，沒有交易回滾能力；重匯先建立實體備份表，
 * 失敗時自動恢復，成功且筆數驗證後才刪除暫存備份。
 */
function sriCommit(PDO $db, int $sourceId, string $database, array $snapshot, string $hash,
    array $map, int $tourNo, array $details, array $games, string $mode): array {

    if (!in_array($mode, ['new', 'existing'], true)) throw new RuntimeException('請選擇有效的匯入方式。');
    if ($sourceId < 1) throw new RuntimeException('Sched 比賽編號無效。');
    if ($mode === 'existing' && ($tourNo < 1 || $tourNo > 999999)) {
        throw new RuntimeException('請選擇有效的現有排名賽號。');
    }
    $src = $snapshot['tournament'];
    if ((string)$src['game_type'] !== '五子' || !in_array($src['system_type'], ['瑞士制', '單循環', '雙循環'], true)) {
        throw new RuntimeException('只允許匯入 Sched 的五子棋瑞士制／單循環／雙循環比賽。');
    }
    // 戰績表必須使用來源編號，不允許由表單改成其他數字而失去對應。
    if ($mode === 'new') {
        $details['戰績表'] = (string)$sourceId;
        foreach (['賽標', '賽名', '開始', '結束', '棋譜', '戰績', '戰績表', '地點', '規則', '賽制', '等級'] as $field) {
            if (!array_key_exists($field, $details)) throw new RuntimeException('缺少比賽欄位：' . $field);
        }
        if (mb_strlen($details['賽標'], 'UTF-8') > 255) throw new RuntimeException('賽事名稱不可超過 255 字。');
        if (trim((string)$details['賽標']) === '' || trim((string)$details['賽名']) === '') {
            throw new RuntimeException('賽事名稱與比賽組別都不可空白。');
        }
        $start = (string)$details['開始'];
        $end = (string)$details['結束'];
        if (!sriDate($start) || !sriDate($end) || $end < $start) throw new RuntimeException('比賽開始／結束日期不正確。');
        if ($details['戰績'] !== '' && !preg_match('/^\d{6}$/', (string)$details['戰績'])) {
            throw new RuntimeException('戰績請使用 YYMMDD 六位數日期格式。');
        }
        $level = filter_var($details['等級'], FILTER_VALIDATE_INT);
        if ($level === false || $level < 0 || $level > 6) throw new RuntimeException('請選擇 0～6 的比賽等級。');
        $details['等級'] = $level;
        sriCheckTournamentColumns($db, array_merge(['賽號' => 1], $details));
    }

    sriValidateImportedGames($games, $map);
    $gameMeta = swissTableColumns($db, 'GAME');
    $prepared = [];
    foreach ($games as $game) {
        $values = ['輪次' => (int)$game['round'],
            'P1' => $game['a'] ? (int)$map[$game['a']] : (($gameMeta['P1']['Null'] === 'YES') ? null : 0),
            'P2' => (int)$map[$game['b']],
            '勝負' => $game['result'], '備註' => $game['memo']];
        // 匯入不計算歷史等級分，重建正式排名時另行補入。
        foreach (['P1分', 'P2分'] as $field) {
            if (isset($gameMeta[$field])) {
                $values[$field] = ($gameMeta[$field]['Null'] ?? 'NO') === 'YES' ? null : 0;
            }
        }
        $prepared[] = $values;
    }
    if (!$prepared) throw new RuntimeException('沒有可匯入的對局，原 GAME 不會刪除。');

    $lockName = 'rank_sched_import_all';
    $lock = $db->prepare('SELECT GET_LOCK(?,15)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('無法取得匯入鎖，請稍後再試。');

    $backup = '';
    $createdTour = false;
    $deletedOldGames = false;
    $linkChanged = false;
    $originalLink = null;
    $oldCount = 0;
    try {
        // 在鎖內重新確認來源／目標的對應，避免重複匯入時誤選另一個賽號。
        $linked = sriExisting($db, $sourceId);
        if ($linked !== null) {
            $linkedTour = (int)$linked['rank_tournament_id'];
            if ($mode !== 'existing' || $tourNo !== $linkedTour) {
                throw new RuntimeException('Sched #' . $sourceId . ' 已對應排名賽號 ' . $linkedTour . '，請重新讀取後同步更新。');
            }
        } elseif ($mode === 'new') {
            $tourNo = 1 + (int)$db->query('SELECT COALESCE(MAX(' . sriQ('賽號') . '),0) FROM ' . sriQ('UI_TOURNAMENT'))->fetchColumn();
            if ($tourNo < 1 || $tourNo > 999999) throw new RuntimeException('無法分配有效的新賽號。');
        }

        $stmt = $db->prepare('SELECT ' . sriQ('賽號') . ',' . sriQ('賽名') . ',' .
            sriQ('賽制') . ',' . sriQ('戰績表') . ' FROM ' . sriQ('UI_TOURNAMENT') .
            ' WHERE ' . sriQ('賽號') . '=? LIMIT 1');
        $stmt->execute([$tourNo]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($mode === 'new') {
            if ($target) throw new RuntimeException('新賽號 ' . $tourNo . ' 已被使用，請重新匯入。');
            $dup = $db->prepare('SELECT ' . sriQ('賽號') . ' FROM ' . sriQ('UI_TOURNAMENT') .
                ' WHERE ' . sriQ('賽名') . '=? AND ' . sriQ('開始') . '=? LIMIT 1');
            $dup->execute([(string)$details['賽名'], (string)$details['開始']]);
            if (($old = $dup->fetchColumn()) !== false) {
                throw new RuntimeException('同名同日期的比賽已存在（賽號 ' . $old . '），請改選現有比賽。');
            }
        } else {
            if (!$target) throw new RuntimeException('排名賽號 ' . $tourNo . ' 不存在，請重新查詢選擇。');
            if (trim((string)$target['賽制']) !== trim((string)$src['system_type'])) {
                throw new RuntimeException('既有比賽的賽制（' . $target['賽制'] .
                    '）與 Sched（' . $src['system_type'] . '）不同，請先確認。');
            }
            $originalLink = $target['戰績表'];
            $linkedId = trim((string)($originalLink ?? ''));
            if ($linkedId !== '' && $linkedId !== (string)$sourceId) {
                throw new RuntimeException('排名賽號 ' . $tourNo . ' 的戰績表已對應 Sched #' .
                    $linkedId . '，不可覆蓋其他來源的對局。');
            }
        }

        if ($mode === 'existing') {
            $backup = 'GAME_SCHED_BACKUP_' . $tourNo . '_' . bin2hex(random_bytes(5));
            // 保留原始欄位和所有內容（包括棋譜、起始分等），失敗可原樣恢復。
            $db->exec('CREATE TABLE ' . sriQ($backup) . ' LIKE ' . sriQ('GAME'));
            require_once __DIR__ . '/lib/game-copy.php';
            $gameColumns = rankGameCopyColumns($db);
            $copy = $db->prepare('INSERT INTO ' . sriQ($backup) .
                " ($gameColumns) SELECT $gameColumns FROM `GAME` WHERE tournament_id=?");
            $copy->execute([$tourNo]);
            $oldCount = (int)$db->query('SELECT COUNT(*) FROM ' . sriQ($backup))->fetchColumn();
            $countSql = $db->prepare('SELECT COUNT(*) FROM ' . sriQ('UI_GAME') .
                ' WHERE ' . sriQ('比賽') . '=?');
            $countSql->execute([$tourNo]);
            if ($oldCount !== (int)$countSql->fetchColumn()) {
                throw new RuntimeException('舊 GAME 備份筆數不符，禁止刪除原資料。');
            }
            if (isset($gameMeta['對局編號'])) {
                // 只沿用原有完整鍵相同的編號，交換先後手屬於另一筆對局。
                $ids = [];
                foreach ($db->query('SELECT round_number,player1_id,player2_id,game_id FROM ' . sriQ($backup)) as $old) {
                    $ids[$old['round_number']][(int)$old['player1_id']][$old['player2_id']] = $old['game_id'];
                }
                foreach ($prepared as $i => $game) {
                    $id = $ids[$game['輪次']][(int)$game['P1']][$game['P2']] ?? null;
                    if ($id !== null) $prepared[$i]['對局編號'] = $id;
                }
            }
            $delete = $db->prepare('DELETE FROM ' . sriQ('UI_GAME') . ' WHERE ' . sriQ('比賽') . '=?');
            $deletedOldGames = true;
            $delete->execute([$tourNo]);
        } else {
            // Sched 以賽標匹配賽事，舊組別重匯不變更所屬賽事。
            $event = $db->prepare('SELECT event_id FROM UI_TOURNAMENT_EVENT WHERE 賽標=?');
            $event->execute([$details['賽標']]);
            $details['event_id'] = $event->fetchColumn();
            if (!$details['event_id']) {
                $db->prepare('INSERT INTO UI_TOURNAMENT_EVENT (賽標) VALUES (?)')->execute([$details['賽標']]);
                $details['event_id'] = (int)$db->lastInsertId();
            }
            if ($details['戰績'] === '') $details['戰績'] = null;
            sriInsert($db, 'TOURNAMENT', array_merge(['賽號' => $tourNo], $details));
            $createdTour = true;
        }

        foreach ($prepared as $values) {
            sriInsert($db, 'GAME', array_merge(['比賽' => $tourNo], $values));
        }
        $check = $db->prepare('SELECT COUNT(*) FROM ' . sriQ('UI_GAME') .
            ' WHERE ' . sriQ('比賽') . '=?');
        $check->execute([$tourNo]);
        if ((int)$check->fetchColumn() !== count($prepared)) {
            throw new RuntimeException('重新匯入 GAME 的筆數驗證失敗。');
        }
        if ($mode === 'existing' && trim((string)($originalLink ?? '')) !== (string)$sourceId) {
            $update = $db->prepare('UPDATE ' . sriQ('UI_TOURNAMENT') . ' SET ' .
                sriQ('戰績表') . '=? WHERE ' . sriQ('賽號') . '=?');
            $update->execute([(string)$sourceId, $tourNo]);
            $linkChanged = true;
        }
        if ($backup !== '') {
            $db->exec('DROP TABLE ' . sriQ($backup));
            $backup = '';
        }
        return ['tour_no' => $tourNo, 'count' => count($prepared),
            'old_count' => $oldCount, 'replaced' => $mode === 'existing'];
    } catch (Throwable $e) {
        $restoreError = null;
        try {
            if ($deletedOldGames) {
                // GAME 使用 MyISAM，不能依賴 rollBack；必須以實體備份還原。
                $clean = $db->prepare('DELETE FROM ' . sriQ('UI_GAME') .
                    ' WHERE ' . sriQ('比賽') . '=?');
                $clean->execute([$tourNo]);
                $db->exec("INSERT INTO `GAME` ($gameColumns) SELECT $gameColumns FROM " . sriQ($backup));
                $verify = $db->prepare('SELECT COUNT(*) FROM ' . sriQ('UI_GAME') .
                    ' WHERE ' . sriQ('比賽') . '=?');
                $verify->execute([$tourNo]);
                if ((int)$verify->fetchColumn() !== $oldCount) {
                    throw new RuntimeException('回復舊 GAME 筆數不符。');
                }
            } elseif ($createdTour) {
                $db->prepare('DELETE FROM ' . sriQ('UI_GAME') . ' WHERE ' .
                    sriQ('比賽') . '=?')->execute([$tourNo]);
                $db->prepare('DELETE FROM ' . sriQ('UI_TOURNAMENT') . ' WHERE ' .
                    sriQ('賽號') . '=?')->execute([$tourNo]);
            }
            if ($linkChanged) {
                $db->prepare('UPDATE ' . sriQ('UI_TOURNAMENT') . ' SET ' .
                    sriQ('戰績表') . '=? WHERE ' . sriQ('賽號') . '=?')->execute([$originalLink, $tourNo]);
            }
            if ($backup !== '') {
                $db->exec('DROP TABLE ' . sriQ($backup));
                $backup = '';
            }
        } catch (Throwable $rollbackError) {
            $restoreError = $rollbackError;
        }
        if ($restoreError !== null) {
            throw new RuntimeException('Sched 匯入失敗，且還原 GAME 時發生錯誤：' .
                $restoreError->getMessage() . '。備份表 ' . $backup .
                ' 已保留，請勿再次匯入，先由管理員恢復資料。', 0, $e);
        }
        throw $e;
    } finally {
        try {
            $unlock = $db->prepare('SELECT RELEASE_LOCK(?)');
            $unlock->execute([$lockName]);
        } catch (Throwable $ignored) {
            // 關閉 MySQL 連線時亦會釋放命名鎖。
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['lookup'] ?? '') === 'tournaments') {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        $items = sriFindTournaments($MYSQL, (string)($_GET['name'] ?? ''), (string)($_GET['date'] ?? ''));
        echo json_encode(['ok' => true, 'items' => $items], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

if (empty($_SESSION['rank_sched_import_csrf'])) $_SESSION['rank_sched_import_csrf'] = bin2hex(random_bytes(32));
$csrf = (string)$_SESSION['rank_sched_import_csrf'];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$rawSourceId = $isPost ? ($_POST['source_id'] ?? null) : ($_GET['id'] ?? null);
$sourceId = 0;
$error = ''; $success = ''; $snapshot = null; $rankPlayers = []; $match = [];
$games = []; $gameErrors = []; $warnings = []; $existing = null;
$sourceDatabase = ''; $defaultTitle = ''; $defaultName = ''; $start = ''; $end = '';
$ruleOptions = []; $formatOptions = [];
$postedMap = is_array($_POST['map'] ?? null) ? $_POST['map'] : [];
try {
    [$srcPdo, $srcPrefix, $sourceDatabase] = sriSource($MYSQL);
    if ($rawSourceId === null) {
        if ($isPost) throw new RuntimeException('缺少 Sched 來源比賽編號，請重新讀取比賽。');
        // 初次進入（未指定 ?id=）時，從來源資料表找最新建立的組別。
        $sourceId = (int)$srcPdo->query('SELECT COALESCE(MAX(id),0) FROM ' . $srcPrefix . 'tournaments')->fetchColumn();
        if ($sourceId < 1) throw new RuntimeException('Sched 尚未建立任何比賽。');
    } else {
        // 手動選擇的編號與匯入 POST 都必須忠實使用，不可暗中改成最新比賽。
        $checkedSourceId = filter_var($rawSourceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($checkedSourceId === false) throw new RuntimeException('請輸入正確的 Sched 比賽編號。');
        $sourceId = (int)$checkedSourceId;
    }
    $snapshot = sriLoad($srcPdo, $srcPrefix, $sourceId);
    $fingerprint = sriFingerprint($snapshot);
    [$games, $gameErrors, $warnings] = sriGames($snapshot);
    $rankPlayers = sriRankPlayers($MYSQL);
    $match = sriAutoMatch($snapshot['players'], $rankPlayers);
    $existing = sriExisting($MYSQL, (int)$sourceId);
    $src = $snapshot['tournament'];
    $eventName = trim((string)($src['event_name'] ?: $src['name']));
    $groupName = trim((string)$src['group_name']);
    $defaultTitle = $eventName;
    $defaultName = $eventName . ($groupName !== '' ? '－' . $groupName : '');
    $start = substr((string)($src['event_start'] ?: $src['event_date']), 0, 10);
    $end = substr((string)($src['event_end'] ?: $src['event_start'] ?: $src['event_date']), 0, 10);
    $ruleOptions = sriTournamentOptions($MYSQL, '規則');
    $formatOptions = sriTournamentOptions($MYSQL, '賽制');

    if ($isPost && ($_POST['action'] ?? '') === 'import') {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('表單驗證失效，請重新整理再試。');
        if (!hash_equals($fingerprint, (string)($_POST['fingerprint'] ?? ''))) throw new RuntimeException('Sched 比賽內容已變更，請重新檢查最新對局再匯入。');
        if ($gameErrors) throw new RuntimeException('Sched 仍有未完成或無法轉換的對局，請先修正後重新檢查。');
        if ((string)$src['game_type'] !== '五子') throw new RuntimeException('此組別不是五子棋，不可匯入連珠排名系統。');
        $map = sriValidateMap($snapshot['players'], $rankPlayers, $postedMap);
        $mode = $existing !== null ? 'existing' : (string)($_POST['target_mode'] ?? 'new');
        $chosenNo = $existing !== null ? (int)$existing['rank_tournament_id'] :
            ($mode === 'existing' ? (int)($_POST['existing_tour_no'] ?? 0) : 0);
        $details = [];
        if ($mode === 'new') {
            $fields = [
                '賽標' => 'tour_title', '賽名' => 'tour_name',
                '開始' => 'start_date', '結束' => 'end_date',
                '棋譜' => 'record_link', '戰績' => 'score_link',
                '戰績表' => 'schedule_link', '地點' => 'venue',
                '規則' => 'rule_name', '賽制' => 'system_name', '等級' => 'level',
            ];
            foreach ($fields as $column => $inputName) {
                $raw = $_POST[$inputName] ?? '';
                if (!is_string($raw)) throw new RuntimeException('比賽欄位格式不正確：' . $column);
                $details[$column] = trim($raw);
            }
        }
        $importResult = sriCommit($MYSQL, (int)$sourceId, $sourceDatabase, $snapshot, $fingerprint,
            $map, $chosenNo, $details, $games, $mode);
        $chosenNo = (int)$importResult['tour_no'];
        $count = (int)$importResult['count'];
        $_SESSION['rank_sched_import_flash'] = 'Sched 比賽 #' . $sourceId .
            ($mode === 'existing' ? ' 已同步更新排名賽號 ' : ' 已建立並匯入排名賽號 ') .
            $chosenNo . '。舊對局 ' . (int)$importResult['old_count'] .
            ' 筆，最新匯入 ' . $count .
            ' 筆 GAME。等級分不會自動重算，請執行「一鍵重建正式台灣排名」。';
        header('Location: ?id=' . $sourceId);
        exit;
    }
} catch (Throwable $e) {
    $error = $e->getMessage();
}
if (isset($_SESSION['rank_sched_import_flash'])) {
    $success = (string)$_SESSION['rank_sched_import_flash'];
    unset($_SESSION['rank_sched_import_flash']);
}
?>
<!doctype html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sched 比賽匯入｜台灣連珠排名管理</title>
<link rel="stylesheet" href="../renju.css">
<link rel="stylesheet" href="admin.css?v=20261024a">
<link rel="stylesheet" href="sched-import.css?v=5">
<script src="sched-import.js?v=5" defer></script>
<link rel="stylesheet" href="table-tools.css?v=20261024a">
</head>
<body>
<div class="app">
<?php $rankTopbarActive = 'tournaments'; require __DIR__ . '/topbar.php'; ?>
<main class="sri-main">
<header class="sri-head">
  <div><h1>匯入 Sched 比賽</h1><p>先核對棋士與對局，確認後才會寫入 TOURNAMENT 和 GAME。</p></div>
  <a class="btn" href="./?view=tournaments">← 返回比賽</a>
</header>
<?php if ($error !== ''): ?><div class="sri-alert sri-error"><?= sriH($error) ?></div><?php endif; ?>
<?php if ($success !== ''): ?><div class="sri-alert sri-success"><?= sriH($success) ?></div><?php endif; ?>
<section class="sri-panel">
  <h2>1. 選擇 Sched 比賽</h2>
  <form method="get" class="sri-inline">
    <label for="source-id">Sched 比賽編號</label>
    <input type="number" id="source-id" name="id" min="1" required value="<?= $sourceId > 0 ? (int)$sourceId : '' ?>">
    <button class="btn primary" type="submit">讀取並核對</button>
    <?php if ($snapshot): ?>
      <span class="sri-source-details" aria-live="polite">
        <span>賽事名稱：<strong><?= sriH($eventName) ?></strong></span>
        <span>組別：<strong><?= sriH($groupName !== '' ? $groupName : '未設定') ?></strong></span>
      </span>
      <a href="<?= sriH('/Sched/game.html?id=' . (int)$sourceId) ?>" target="_blank" rel="noopener noreferrer">查看來源戰績 ↗</a>
    <?php endif; ?>
  </form>
</section>
<?php if ($snapshot): ?>
<?php $source = $snapshot['tournament']; ?>
<section class="sri-panel">
<h2>2. 比賽與對局檢查</h2>
<div class="sri-facts">
  <span>名稱：<b><?= sriH($defaultName) ?></b></span>
  <span>棋種：<b><?= sriH($source['game_type']) ?></b></span>
  <span>賽制：<b><?= sriH($source['system_type']) ?></b></span>
  <span>棋士：<b><?= count($snapshot['players']) ?></b> 人</span>
  <span>來源對陣：<b><?= count($snapshot['pairings']) ?></b> 筆</span>
  <span>可匯入 GAME：<b><?= count($games) ?></b> 筆</span>
</div>
<?php if ($existing): ?>
<div class="sri-alert sri-success">此 Sched 比賽已對應排名賽號 <?= sriH($existing['rank_tournament_id']) ?>，可重新匯入並完全取代該賽號的舊 GAME。
<a href="swiss.php?TOUR=<?= (int)$existing['rank_tournament_id'] ?>">查看排名戰績</a></div>
<?php endif; ?>
<?php if ($gameErrors): ?><div class="sri-alert sri-error"><strong>無法匯入，請先處理：</strong><ul><?php foreach ($gameErrors as $detail): ?><li><?= sriH($detail) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<?php if ($warnings): ?><div class="sri-alert sri-warning"><strong>提醒：</strong><ul><?php foreach ($warnings as $detail): ?><li><?= sriH($detail) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<p class="sri-muted">正式對局依先手方寫入 P1，勝負換算為排名系統的 2 分制。輪空不填 P1，參賽棋士記在 P2；未完成與無法轉換的成績會阻止匯入。重匯時會完整刪除該排名賽號的舊 GAME 再重新建立，其他賽號不受影響。此步驟不修改 Sched 來源及正式排名分數；完成後請重新重建等級分。</p>
<details class="sri-game-preview">
<summary>查看將匯入的 <?= count($games) ?> 筆對局</summary>
<div class="sri-table-scroll"><table class="sri-table"><thead><tr><th>輪次</th><th>先手／特殊</th><th>後手／輪空棋士</th><th>勝負（P1 得分）</th><th>備註</th></tr></thead><tbody>
<?php
$sourceNames = [];
foreach ($snapshot['players'] as $person) $sourceNames[(int)$person['id']] = (string)$person['name'];
foreach ($games as $game):
?>
<tr><td><?= (int)$game['round'] ?></td>
<td><?= $game['a'] ? sriH($sourceNames[(int)$game['a']] ?? '未知棋士') : '輪空' ?></td>
<td><?= sriH($sourceNames[(int)$game['b']] ?? '未知棋士') ?></td>
<td><?= sriH($game['result']) ?></td>
<td><?= sriH($game['memo']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
</details>

</section>
<form method="post" class="sri-import">
<input type="hidden" name="action" value="import">
<input type="hidden" name="source_id" value="<?= (int)$sourceId ?>">
<input type="hidden" name="csrf" value="<?= sriH($csrf) ?>">
<input type="hidden" name="fingerprint" value="<?= sriH($fingerprint) ?>">
<section class="sri-panel">
<h2>3. 核對 PLAYER 棋士身分</h2>
<p class="sri-muted">姓名唯一相符時帶入代號。沒有符合或同名多人時，請輸入正確的 PLAYER 代號；若棋士尚未建立，先點「新增棋士」，建立後再重新讀取。</p>
<div class="sri-table-scroll"><table class="sri-table"><thead><tr><th>籤號</th><th>Sched 姓名</th><th>目前比對</th><th>PLAYER 代號</th><th>操作</th></tr></thead><tbody>
<?php foreach ($snapshot['players'] as $person):
  $sid = (int)$person['id'];
  $candidates = $match[$sid]['candidates'];
  $defaultId = $match[$sid]['auto'];
  $selected = array_key_exists($sid, $postedMap) ? (string)$postedMap[$sid] : (string)($defaultId ?: '');
?>
<tr>
<td><?= (int)$person['draw_no'] ?></td>
<td><?= sriH($person['name']) ?><?= !empty($person['withdrawn']) ? '（棄賽）' : '' ?></td>
<td><?php if (count($candidates) === 1): ?><span class="sri-ok">唯一符合：<?= sriH($candidates[0]['姓名']) ?></span>
<?php elseif (count($candidates) > 1): ?><span class="sri-issue">同名 <?= count($candidates) ?> 人，需確認</span>
<span class="sri-muted"><?= sriH(implode('、', array_map(static fn($x) => $x['代號'], $candidates))) ?></span>
<?php else: ?><span class="sri-issue">尚未找到</span><?php endif; ?></td>
<td><input type="number" name="map[<?= $sid ?>]" min="1" value="<?= sriH($selected) ?>" placeholder="輸入既有棋士代號" aria-label="<?= sriH($person['name']) ?> 對應 PLAYER 代號" required></td>
<td><a href="./?view=players&amp;q=<?= rawurlencode((string)$person['name']) ?>" target="_blank" rel="noopener noreferrer">搜尋棋士</a>
<a href="./?view=players&amp;new=1&amp;name=<?= rawurlencode((string)$person['name']) ?>" target="_blank" rel="noopener noreferrer">新增棋士</a></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
</section>
<section class="sri-panel">
<h2>4. 匯入比賽</h2>
<?php if ($existing): ?>
<div class="sri-alert sri-warning">重新匯入時，將刪除排名賽號 <?= (int)$existing['rank_tournament_id'] ?> 的全部舊 GAME，再以目前 Sched 已完成對局重新建立；此操作不會修改該比賽的賽名、日期、規則等設定。</div>
<input type="hidden" name="target_mode" value="existing">
<input type="hidden" name="existing_tour_no" value="<?= (int)$existing['rank_tournament_id'] ?>">
<?php else: ?>
<div class="sri-target-options" role="group" aria-label="匯入方式">
  <label><input type="radio" name="target_mode" value="new" <?= ($_POST['target_mode'] ?? 'new') !== 'existing' ? 'checked' : '' ?>> 新增比賽</label>
  <label><input type="radio" name="target_mode" value="existing" <?= ($_POST['target_mode'] ?? '') === 'existing' ? 'checked' : '' ?>> 匯入至現有比賽</label>
</div>
<div id="sri-create-fields">
  <div class="sri-form-grid">
    <datalist id="event-labels">
    <?php foreach ($MYSQL->query('SELECT 賽標 FROM UI_TOURNAMENT_EVENT ORDER BY event_id DESC') as $event): ?>
        <option value="<?= sriH($event['賽標']) ?>"></option>
    <?php endforeach; ?>
    </datalist>
    <label class="sri-field-wide">賽事名稱（選擇既有賽事或填入新賽事名稱）<input type="text" list="event-labels" maxlength="255" name="tour_title" value="<?= sriH($_POST['tour_title'] ?? $defaultTitle) ?>" required></label>
    <label class="sri-field-wide">比賽組別 <input type="text" name="tour_name" value="<?= sriH($_POST['tour_name'] ?? $defaultName) ?>" required></label>
    <label>開始日期 <input type="date" name="start_date" id="sri-start-date" value="<?= sriH($_POST['start_date'] ?? $start) ?>" required></label>
    <label>結束日期 <input type="date" name="end_date" value="<?= sriH($_POST['end_date'] ?? $end) ?>" required></label>
    <label>比賽等級 <select name="level"><?php for ($i = 0; $i <= 6; $i++): ?><option value="<?= $i ?>" <?= (string)($_POST['level'] ?? '0') === (string)$i ? 'selected' : '' ?>><?= $i ?><?= $i === 0 ? '（不計等級分）' : '' ?></option><?php endfor; ?></select></label>
    <label>棋譜 <input type="text" name="record_link" value="<?= sriH($_POST['record_link'] ?? '') ?>"></label>
    <label>歷史戰績（選填） <input type="text" name="score_link" value="<?= sriH($_POST['score_link'] ?? '') ?>" placeholder="YYMMDD" inputmode="numeric" pattern="[0-9]{6}"></label>
    <label>戰績表（Sched 編號） <input type="text" name="schedule_link" value="<?= (int)$sourceId ?>" readonly></label>
    <label>地點 <input type="text" name="venue" value="<?= sriH($_POST['venue'] ?? '') ?>"></label>
    <label>規則 <input type="text" name="rule_name" list="sri-rule-options" value="<?= sriH($_POST['rule_name'] ?? '') ?>" autocomplete="off"></label>
    <label>賽制 <input type="text" name="system_name" list="sri-system-options" value="<?= sriH($_POST['system_name'] ?? $source['system_type']) ?>" required autocomplete="off"></label>
  </div>
  <datalist id="sri-rule-options"><?php foreach ($ruleOptions as $option): ?><option value="<?= sriH($option) ?>"></option><?php endforeach; ?></datalist>
  <datalist id="sri-system-options"><?php foreach ($formatOptions as $option): ?><option value="<?= sriH($option) ?>"></option><?php endforeach; ?></datalist>
</div>
<div id="sri-existing-fields" hidden data-selected="<?= sriH($_POST['existing_tour_no'] ?? '') ?>">
  <div class="sri-alert sri-warning">選擇現有比賽後，本次匯入會刪除該排名賽號的全部舊 GAME，再完整寫入這場 Sched 的對局；原有比賽名稱、日期及其他設定不變。</div>
  <div class="sri-tour-search">
    <label>比賽日期 <input type="date" id="sri-tour-date" value="<?= sriH($start) ?>"></label>
    <label>名稱或賽號 <input type="search" id="sri-tour-name" placeholder="輸入比賽名稱或賽號"></label>
    <button type="button" class="btn" id="sri-search-tours">搜尋比賽</button>
  </div>
  <label class="sri-tour-select-label">選擇現有比賽
    <select name="existing_tour_no" id="sri-existing-tour" required disabled>
      <option value="">請先搜尋並選擇比賽</option>
    </select>
  </label>
  <p id="sri-tour-search-status" class="sri-muted" role="status" aria-live="polite"></p>
</div>
<?php endif; ?>
<button type="submit" class="btn primary" id="sri-submit" <?= $gameErrors || $source['game_type'] !== '五子' ? 'disabled' : '' ?>><?= $existing ? '重新匯入並取代舊對局' : '匯入比賽與對局' ?></button>
</section>
</form>
<?php endif; ?>
</main>
</div>
<script src="table-tools.js?v=20261023a"></script>
<script src="bottom-scroll.js?v=20261024a"></script>
</body></html>
