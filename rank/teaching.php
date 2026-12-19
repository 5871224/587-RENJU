<?php
require_once __DIR__.'/login.php';
require_once dirname(__DIR__).'/teach/storage.php';
header('Cache-Control: private, no-store');
$_SESSION['teach_token']??=bin2hex(random_bytes(32));
$MYSQL->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
if ($_SERVER['REQUEST_METHOD']==='POST' || isset($_GET['image'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (isset($_GET['image'])) { teachImage($MYSQL,true); exit; }
        teachCheck(hash_equals($_SESSION['teach_token'],$_SERVER['HTTP_X_TEACH_TOKEN']??''),'登入逾時，請重新登入');
        $p=unpackTeach(file_get_contents('php://input'));
        $MYSQL->beginTransaction();
        $output=packTeach(teachChange($MYSQL,$p,(string)($schedAuthUser['name']??$schedAuthUser['id']??'admin')));
        $MYSQL->commit();
        echo $output;
    } catch(Throwable $e) {
        if ($MYSQL->inTransaction()) $MYSQL->rollBack();
        http_response_code(400);
        if (!($e instanceof DomainException)) error_log('teach admin: '.$e->getMessage());
        echo packTeach(['error'=>$e instanceof DomainException?$e->getMessage():'處理失敗，請檢查資料或伺服器紀錄']);
    }
    exit;
}
$rankTopbarActive='teaching';
?>
<!doctype html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>教學管理</title>
<link rel="stylesheet" href="/renju.css">
<link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="/teach/lesson.css">
</head><body>
<?php require __DIR__.'/topbar.php'; ?>
<main id="lesson" data-token="<?= $_SESSION['teach_token'] ?>">正在載入教學管理…</main>
<script type="module" src="/teach/admin.js"></script>
</body></html>
