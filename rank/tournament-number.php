<?php
require_once __DIR__ . '/transactions.php';

function changeTournamentNumber(PDO $db, int $from, ?int $to, ?callable $save = null): bool {
    $shift = $to === null;
    $to ??= $from + 1;
    if ($from < 1 || $to < 1 || $to > 2147483647) throw new RuntimeException('請輸入有效的正整數賽號。');
    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        rankRequireCascades($db);
        $db->beginTransaction();
    }
    try {
        $ids = $db->query('SELECT 賽號 FROM UI_TOURNAMENT ORDER BY 賽號 DESC FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array($from, $ids)) throw new RuntimeException('原賽號不存在，請重新載入。');
        $occupied = in_array($to, $ids);
        if ($shift && !$occupied) {
            if ($ownTransaction) $db->rollBack();
            return false;
        }
        if (!$shift && $occupied) throw new RuntimeException('指定賽號已有比賽組別，請先空出賽號。');
        if ($shift && (int)$ids[0] === 2147483647) throw new RuntimeException('賽號已達上限。');

        // 由大到小移動主鍵，六張關聯表由外鍵同步更新。
        $move = $db->prepare('UPDATE UI_TOURNAMENT SET 賽號=? WHERE 賽號=?');
        if ($shift) {
            foreach ($ids as $id) {
                if ($id <= $from) break;
                $move->execute([$id + 1, $id]);
            }
        } else {
            $move->execute([$to, $from]);
        }
        if ($save) $save();
        if ($ownTransaction) $db->commit();
        return true;
    } catch (Throwable $error) {
        if ($ownTransaction && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
