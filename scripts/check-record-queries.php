<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/riftw/record-queries.php';

function assertRecordTest(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

final class RecordMockCursor implements IteratorAggregate
{
    private array $values;
    private int $index = 0;
    public function __construct(array $values) { $this->values = array_values($values); }
    public function fetch(int $mode = PDO::FETCH_ASSOC) {
        return $this->values[$this->index++] ?? false;
    }
    public function fetchAll(int $mode = PDO::FETCH_ASSOC): array { return $this->values; }
    public function execute(array $params): void {}
    public function closeCursor(): void {}
    public function getIterator(): Traversable { return new ArrayIterator($this->values); }
}
final class RecordMockDB
{
    private array $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function query(string $sql): RecordMockCursor { return new RecordMockCursor($this->rows); }
}
final class RecordMockRates
{
    private array $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function prepare(string $sql): RecordMockCursor { return new RecordMockCursor($this->rows); }
    public function query(string $sql): RecordMockCursor { return new RecordMockCursor($this->rows); }
}

// 先結束的賽事可能有較大的賽號。五年界線恰好當日也不算近期。
require_once dirname(__DIR__) . '/riftw/rank-queries.php';
$fixture = new PDO('sqlite::memory:');
$fixture->exec("CREATE TABLE UI_PLAYER(代號 INT,姓名 TEXT,顯示 INT);
    CREATE TABLE UI_DEN_DETAIL(序號 INT,代號 INT,日期 TEXT,段位 TEXT);
    CREATE TABLE UI_RANK(比賽 INT,代號 INT,績分 REAL);
    CREATE TABLE UI_TOURNAMENT(賽號 INT,結束 TEXT);
    CREATE TABLE UI_GAME(比賽 INT,P1 INT,P2 INT,勝負 REAL,備註 TEXT);
    INSERT INTO UI_PLAYER VALUES(1,'甲',1),(2,'乙',1),(3,'丙',1);
    INSERT INTO UI_TOURNAMENT VALUES(197,'2016-12-11'),(201,'2016-11-27'),(202,'2011-11-27');
    INSERT INTO UI_RANK VALUES(197,1,1800),(197,2,1900),(201,1,1850),(202,3,1700);
    INSERT INTO UI_GAME VALUES(197,2,1,2,NULL),(201,1,3,1,''),(201,NULL,1,0,'輪空'),
        (201,1,3,0,'特殊'),(202,3,1,2,'');");
[$main,$short,$old] = rankingRows($fixture,'2016-11-27','2011-11-27');
assertRecordTest(!$main && count($short)===1 && $short[0]['代號']===1 && $short[0]['對局數']===2,
    '提前讀到未結束比賽，或輪空與特殊局誤計');
assertRecordTest(count($old)===1 && $old[0]['代號']===3, '五年界線錯誤');
$ratesByDate = recordRateBoards($fixture,'2016-11-27','2011-11-27',true);
assertRecordTest(count($ratesByDate['games'])===2 && $ratesByDate['games'][0]['和']===1
    && $ratesByDate['games'][0]['對局數']===1, '五年統計應依實際對局日期');
[, $short] = rankingRows($fixture,'2016-12-11','2011-12-11');
assertRecordTest(array_column($short,'代號')===[2,1] && (int)$short[1]['績分']===1850,
    '已結束的比賽須列入，績分仍依賽號取最後一筆');

// 依棋士代號判斷較早取得同段級的人數。
// 同日並列，同名不同代號須分開計算。
$denFixture = [
    ['代號'=>1,'姓名'=>'甲','段位'=>'初段','日期'=>'2001-01-01','生日'=>'1990-01-01','天數'=>4018,'年紀'=>'11.0000','性別'=>1,'段序'=>1],
    ['代號'=>2,'姓名'=>'甲','段位'=>'初段','日期'=>'2002-01-01','生日'=>'1990-01-01','天數'=>4383,'年紀'=>'12.0000','性別'=>1,'段序'=>1],
    ['代號'=>3,'姓名'=>'丙','段位'=>'初段','日期'=>'2003-01-01','生日'=>'1990-01-01','天數'=>4748,'年紀'=>'13.0000','性別'=>2,'段序'=>1],
    ['代號'=>4,'姓名'=>'丁','段位'=>'初段','日期'=>'2004-01-01','生日'=>'1990-01-01','天數'=>5113,'年紀'=>'14.0000','性別'=>1,'段序'=>1],
    ['代號'=>5,'姓名'=>'戊','段位'=>'初段','日期'=>'2005-01-01','生日'=>'1990-01-01','天數'=>5479,'年紀'=>'15.0000','性別'=>1,'段序'=>1],
    ['代號'=>6,'姓名'=>'己','段位'=>'初段','日期'=>'2005-06-01','生日'=>'1990-01-01','天數'=>5479,'年紀'=>'15.0000','性別'=>1,'段序'=>1],
    ['代號'=>7,'姓名'=>'庚','段位'=>'初段','日期'=>'2006-01-01','生日'=>'1990-01-01','天數'=>5844,'年紀'=>'16.0000','性別'=>1,'段序'=>1],
    ['代號'=>8,'姓名'=>'甲','段位'=>'初段','日期'=>'2007-01-01','生日'=>'1990-01-01','天數'=>6209,'年紀'=>'17.0000','性別'=>1,'段序'=>1],
];
foreach (['early'=>'日期', 'young'=>'天數'] as $mode=>$key) {
    $expected = [];
    foreach ($denFixture as $row) {
        $earlier = [];
        foreach ($denFixture as $other) {
            if ($other['段位'] === $row['段位'] && $other[$key] < $row[$key]) {
                $earlier[$other['代號']] = true;
            }
        }
        if (count($earlier) < 5) $expected[] = $row['姓名'] . $row['日期'];
    }
    $actual = array_map(static fn($r) => $r['姓名'] . $r['日期'], recordDenFirstFive($denFixture, $mode));
    sort($expected);
    sort($actual);
    assertRecordTest($expected === $actual, "段位 {$mode} 舊版 DISTINCT/日期並列條件不一致");
}

// 四種連續對局只須查詢同一份雙方視角的排序序列。
$streakData = [];
for ($i=1; $i<=66; ++$i) {
    $value = $i<=9 ? 2 : ($i<=16 ? 1 : 0);
    $streakData[] = [
        '代號'=>1, '姓名'=>'甲', '比賽'=>$i, '輪次'=>1, '對手'=>2,
        '勝負'=>$value, '方位'=>1, '開始'=>'2020-01-01', '結束'=>'2020-12-31'
    ];
}
$streaks = recordConsecutiveBoards(new RecordMockDB($streakData));
assertRecordTest(count($streaks['win'])===1 && (int)$streaks['win'][0]['連勝']===9, '連勝分組錯誤');
assertRecordTest(count($streaks['unbeaten'])===1 && (int)$streaks['unbeaten'][0]['連勝']===16, '不敗分組錯誤');
assertRecordTest(count($streaks['draw'])===1 && (int)$streaks['draw'][0]['連勝']===7, '連和分組錯誤');
assertRecordTest(count($streaks['nondraw'])===1 && (int)$streaks['nondraw'][0]['連勝']===50, '不和分組錯誤');

// 原有模板固定讀取「勝率」，應映射為每張榜單實際的百分比。
$rates = recordRateBoards(new RecordMockRates([
    ['代號'=>1,'姓名'=>'甲','勝'=>16,'和'=>2,'負'=>2,'對局數'=>20,
     '得分率'=>'85.00','勝率'=>'80.00','和棋率'=>'10.00','年平均'=>'4.0'],
    ['代號'=>2,'姓名'=>'乙','勝'=>10,'和'=>6,'負'=>4,'對局數'=>20,
     '得分率'=>'65.00','勝率'=>'50.00','和棋率'=>'30.00','年平均'=>'4.0'],
]), '2026-10-11', '2021-10-11');
assertRecordTest((float)$rates['score'][0]['勝率']===85.0, '得分率未對應舊模板');
assertRecordTest((float)$rates['wins'][0]['勝率']===80.0, '勝率未對應舊模板');
assertRecordTest((float)$rates['draws'][0]['勝率']===30.0, '和棋率未對應舊模板');

$demographics = recordDemographicBoards(new RecordMockDB([
    ['性別'=>1,'生日'=>'1990-02-01','月日'=>201],
    ['性別'=>1,'生日'=>'1990-03-01','月日'=>301],
    ['性別'=>2,'生日'=>'1990-04-01','月日'=>401],
    ['性別'=>null,'生日'=>null,'月日'=>null],
]));
assertRecordTest(count($demographics['zodiac'])===3, '星座人數統計錯誤');
assertRecordTest(array_sum(array_column($demographics['zodiac'],'人數'))===3, '生日母體錯誤');

echo "Record refactor regression fixtures passed (promotion ties, streaks, rates, demographics).\n";
