<?php
// 僅複製實體可寫欄位，保留對局編號，由 MySQL 重新產生對局類型和唯一鍵。
function rankGameCopyColumns(PDO $db): string {
    $columns = [];
    foreach ($db->query('SHOW COLUMNS FROM `GAME`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (str_contains($row['Extra'], ' GENERATED')) continue;
        $columns[] = '`' . str_replace('`', '``', $row['Field']) . '`';
    }
    return implode(',', $columns);
}
