<?php
// 部署與資料庫切換之間，禁止在缺少連動外鍵的舊表上執行多表寫入。
function rankRequireCascades(PDO $db): void {
    $count = $db->query("SELECT COUNT(DISTINCT TABLE_NAME)
        FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='TOURNAMENT'
          AND UPDATE_RULE='CASCADE' AND TABLE_NAME IN ('GAME','RANK','DEN','SUMMARY','MEIJIN','SITE_NOTICE')
          AND @@foreign_key_checks=1")->fetchColumn();
    if ((int)$count !== 6) throw new RuntimeException('賽事資料庫尚未完成轉換，請稍後再試。');
}
