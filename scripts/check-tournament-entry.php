<?php
declare(strict_types=1);

require_once __DIR__ . '/../rank/swiss-lib.php';
require_once __DIR__ . '/../rank/lib/game-copy.php';

function checkEntry(bool $ok): void {
    if (!$ok) throw new RuntimeException('參賽與輪空驗證失敗');
}

foreach (['0',''] as $p1) {
    $bye = rankGameFields(['P1'=>$p1,'P2'=>'9','備註'=>'輪空','對局編號'=>7,'對局類型'=>'normal']);
    checkEntry($bye === ['P1'=>'','P2'=>'9','備註'=>'輪空']);
}
foreach ([['1','2','輪空'],['','2',''],['1','0','']] as [$a,$b,$note]) {
    try {
        rankGameFields(['P1'=>$a,'P2'=>$b,'備註'=>$note]);
        throw new LogicException('錯誤對局不應通過');
    } catch (RuntimeException $e) {}
}
checkEntry(swissIsSpecialGame(['對局類型'=>'bye','P1'=>null]));
checkEntry(!swissIsSpecialGame(['對局類型'=>'normal','備註'=>'']));

class EntryFixture extends PDO {
    public function query(string $sql, ?int $fetchMode = null, mixed ...$args): PDOStatement|false {
        if ($sql === 'SHOW COLUMNS FROM `GAME`') {
            return parent::query("SELECT 'game_id' Field,'auto_increment' Extra
                UNION ALL SELECT 'player1_id',''
                UNION ALL SELECT 'player2_id',''
                UNION ALL SELECT 'remarks',''
                UNION ALL SELECT 'game_type','STORED GENERATED'
                UNION ALL SELECT 'player1_key','STORED GENERATED'");
        }
        return parent::query($sql);
    }
}
$db = new EntryFixture('sqlite::memory:');
checkEntry(rankGameCopyColumns($db) === '`game_id`,`player1_id`,`player2_id`,`remarks`');
$db->exec('CREATE TABLE UI_GAME (對局編號 INTEGER PRIMARY KEY, P1 INT, P2 INT, 備註 TEXT)');
swissInsertAdaptive($db, 'GAME', ['對局編號'=>81,'P1'=>null,'P2'=>9,'備註'=>'輪空']);
swissInsertAdaptive($db, 'GAME', ['P1'=>7,'P2'=>9,'備註'=>null]);
checkEntry($db->query('SELECT 對局編號 FROM UI_GAME WHERE P1 IS NULL')->fetchColumn() === 81);
checkEntry($db->query('SELECT 對局編號 FROM UI_GAME WHERE P1=7')->fetchColumn() === 82);
echo "參賽與輪空驗證通過。\n";
