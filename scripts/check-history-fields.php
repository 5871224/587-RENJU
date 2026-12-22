<?php
declare(strict_types=1);
require_once __DIR__ . '/../rank/history-fields.php';

function checkHistory(bool $ok): void {
    if (!$ok) throw new LogicException('歷程資料驗證失敗');
}

$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE PLAYER(player_id INTEGER,player_name TEXT);
    INSERT INTO PLAYER VALUES(1,'甲'),(2,'甲'),(3,'乙');
    CREATE TABLE TOURNAMENT(tournament_id INTEGER);
    INSERT INTO TOURNAMENT VALUES(19);
    CREATE TABLE GRADE(grade_value INTEGER,grade_name TEXT);
    INSERT INTO GRADE VALUES(-12,'１２級'),(1,'初段');");

$den = ['代號'=>'1','姓名'=>'誤填','段位'=>'12級','段數'=>42,'賽號'=>''];
$saved = historyFields($db, 'DEN', $den);
checkHistory($saved === ['代號'=>'1','段數'=>-12,'賽號'=>'']);
checkHistory(historyFields($db,'SUMMARY',['代號'=>'3','賽號'=>'19','姓名'=>'誤填']) === ['代號'=>'3','賽號'=>'19']);
$m = ['賽號'=>'19','衛冕者'=>'','挑戰者'=>'0','名人'=>'3'];
checkHistory(historyFields($db,'MEIJIN',$m) === ['賽號'=>'19','衛冕者'=>'','挑戰者'=>'','名人'=>'3']);
checkHistory(historyFields($db,'MEIJIN',['衛冕者'=>'1','挑戰者'=>'2']+$m)['名人']==='3');
foreach ([['DEN',['段位'=>'不存在']+$den],['DEN',['代號'=>'4']+$den],
          ['SUMMARY',['代號'=>'1','賽號'=>'77']],['MEIJIN',['名人'=>'0']+$m],
          ['MEIJIN',['挑戰者'=>'99']+$m]] as [$table,$input]) {
    try {
        historyFields($db,$table,$input);
        throw new LogicException('應拒絕無效關聯');
    } catch (RuntimeException $e) {}
}
echo "段級、歷程、名人資料驗證通過。\n";
