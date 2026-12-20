<?php
declare(strict_types=1);
require_once __DIR__ . '/../rank/tournament-number.php';

// SQLite 僅測流程。MySQL 的鎖與主鍵更新順序另在七張資料表副本驗證。
class NumberTestDb extends PDO {
    public bool $locked = false;
    public function exec(string $sql): int|false {
        if (str_starts_with($sql, 'LOCK TABLES') || $sql === 'UNLOCK TABLES') {
            $this->locked = $sql !== 'UNLOCK TABLES';
            return 0;
        }
        return parent::exec(explode(' ORDER BY ', $sql)[0]);
    }
}
$db = new NumberTestDb('sqlite::memory:');
$tables = ['TOURNAMENT'=>'賽號','RANK'=>'比賽','GAME'=>'比賽','MEIJIN'=>'賽號','DEN'=>'賽號','SUMMARY'=>'賽號','SITE_NOTICE'=>'tour_id'];
foreach ($tables as $table=>$key) {
    $db->exec("CREATE TABLE UI_$table (`$key` INT)");
    $db->exec("INSERT INTO UI_$table VALUES (179),(180),(181),(308)");
}
$verify = function (array $expected) use ($db, $tables) {
    if ($db->locked) throw new RuntimeException('未解除鎖定');
    foreach ($tables as $table=>$key) {
        $actual = $db->query("SELECT `$key` FROM UI_$table ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN);
        if ($actual !== $expected) throw new RuntimeException($table . ' 關聯賽號不符');
    }
};
changeTournamentNumber($db, 179, null);
$verify([179,181,182,309]);
if (changeTournamentNumber($db, 179, null)) throw new RuntimeException('空號重複位移');
changeTournamentNumber($db, 309, 399);
$verify([179,181,182,399]);
foreach ([181,400] as $target) {
    try {
        changeTournamentNumber($db, 399, $target, static function () use ($target) {
            if ($target === 400) throw new RuntimeException('模擬儲存失敗');
        });
        throw new LogicException('應拒絕覆蓋或回復失敗的編輯');
    } catch (RuntimeException $e) {
        if ($target === 400 && $e->getMessage() !== '模擬儲存失敗') throw $e;
    }
    $verify([179,181,182,399]);
}
echo "七表改號、空號、衝突與回復驗證通過。\n";
