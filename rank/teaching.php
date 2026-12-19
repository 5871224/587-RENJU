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
// The same Vite assets serve the event brief and lesson editors.
$entry=@file_get_contents(dirname(__DIR__).'/Sched/brief.html') ?: '';
preg_match('~src="(/Sched/assets/brief-[a-zA-Z0-9_-]+\.js)"~',$entry,$module);
preg_match_all('~href="(/Sched/assets/[a-zA-Z0-9_.-]+\.css)"~',$entry,$styles);
?>
<!doctype html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>教學管理</title>
<style>
@layer website, brief;
@import url("/renju.css") layer(website);
<?php foreach (array_unique($styles[1]) as $sheet): ?>
@import url("<?= $sheet ?>") layer(brief);
<?php endforeach; ?>
</style>
<link rel="stylesheet" href="admin.css">
<link rel="stylesheet" href="/teach/lesson.css?v=20261219c">
</head><body>
<?php require __DIR__.'/topbar.php'; ?>
<main id="lesson" data-lesson-editor="<?= $module[1]??'' ?>" data-token="<?= $_SESSION['teach_token'] ?>">正在載入教學管理…</main>
<script type="module" src="/teach/admin.js?v=20261219c"></script>
</body></html>
