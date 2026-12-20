<?php

// 同時包含 MyISAM、InnoDB。鎖住所有關聯表，失敗時反向執行已完成的位移。
function changeTournamentNumber(PDO $db, int $from, ?int $to, ?callable $save = null): bool {
    $targets = [
        'UI_GAME' => '比賽', 'UI_RANK' => '比賽', 'UI_DEN' => '賽號',
        'UI_MEIJIN' => '賽號', 'UI_SUMMARY' => '賽號', 'UI_SITE_NOTICE' => 'tour_id',
        'UI_TOURNAMENT' => '賽號',
    ];
    $shift = $to === null;
    $to ??= $from + 1;
    if ($from < 1 || $to < 1 || $to > 2147483647) throw new RuntimeException('請輸入有效的正整數賽號。');
    $undo = [];
    $db->exec('LOCK TABLES `' . implode('` WRITE, `', array_keys($targets)) . '` WRITE');
    try {
        if (!$db->query("SELECT 1 FROM UI_TOURNAMENT WHERE 賽號=$from")->fetchColumn()) {
            throw new RuntimeException('原賽號不存在，請重新載入。');
        }
        $occupied = $db->query("SELECT 1 FROM UI_TOURNAMENT WHERE 賽號=$to")->fetchColumn();
        if ($shift && !$occupied) return false;
        if (!$shift && $occupied) throw new RuntimeException('指定賽號已有比賽組別，請先空出賽號。');
        foreach ($targets as $table => $key) {
            $limit = $shift ? 2147483647 : $to;
            if ($db->query("SELECT 1 FROM `$table` WHERE `$key`=$limit LIMIT 1")->fetchColumn()) {
                throw new RuntimeException('目標賽號已被使用，請先核對關聯資料。');
            }
        }
        foreach ($targets as $table => $key) {
            $update = "UPDATE `$table` SET `$key`=";
            if ($shift) {
                $sql = "$update`$key`+1 WHERE `$key`>$from ORDER BY `$key` DESC";
                $reverse = "$update`$key`-1 WHERE `$key`>$to ORDER BY `$key` ASC";
            } else {
                $sql = "$update$to WHERE `$key`=$from";
                $reverse = "$update$from WHERE `$key`=$to";
            }
            if ($db->exec($sql)) $undo[] = $reverse;
        }
        if ($save) $save();
        return true;
    } catch (Throwable $error) {
        foreach (array_reverse($undo) as $sql) $db->exec($sql);
        throw $error;
    } finally {
        $db->exec('UNLOCK TABLES');
    }
}
