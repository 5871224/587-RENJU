<?php
require_once __DIR__.'/storage.php';
if (isset($_GET['data']) || isset($_GET['image'])) {
    require_once dirname(__DIR__).'/riftw/login.php';
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $MYSQL->beginTransaction();
        if (isset($_GET['image'])) {teachImage($MYSQL,false);exit;}
        $result=teachList($MYSQL,false);
        if (!empty($_GET['id'])) $result['doc']=teachLive($MYSQL,(int)$_GET['id']);
        $MYSQL->commit();
        echo packTeach($result);
    } catch(Throwable $e) {
        http_response_code(404);
        if (!($e instanceof DomainException)) error_log('teach catalog: '.$e->getMessage());
        echo packTeach(['error'=>$e instanceof DomainException?$e->getMessage():'新版教學尚未開放']);
    }
    exit;
}
?>
<!doctype html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>教學</title>
<link rel="stylesheet" href="/renju.css?v=20261219lesson">
<link rel="stylesheet" href="lesson.css?v=20261219e">
</head><body>
<?php
$menu=file_get_contents(dirname(__DIR__).'/menu.html');
if (preg_match('~<body[^>]*>(.*)</body>~is',$menu,$matches)) echo $matches[1];
?>
<main id="lesson">正在載入教學…</main>
<script type="module" src="catalog.js?v=20261219import"></script>
</body></html>
