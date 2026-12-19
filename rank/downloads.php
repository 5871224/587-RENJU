<?php
declare(strict_types=1);
require_once __DIR__.'/login.php';
require_once __DIR__.'/action-icons.php';
require_once dirname(__DIR__).'/download-lib.php';

require_once dirname(__DIR__).'/download-storage.php';

$_SESSION['download_csrf'] ??= bin2hex(random_bytes(32));
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
    header('Content-Type: application/json; charset=utf-8');
    if (!hash_equals($_SESSION['download_csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        http_response_code(403);
        exit('{"error":"請重新登入後再試。"}');
    }
}
try {
    if ($post) {
        if (isset($_GET['upload'])) {
            echo json_encode(uploadDownloadPart($MYSQL, $_POST, $_FILES['part'] ?? []), JSON_THROW_ON_ERROR);
            exit;
        }
        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        if (strlen($raw) > 1048576) throw new InvalidArgumentException('頁面內容超過 1 MB。');
        $input = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_int($input['revision'] ?? null) || !is_array($input['page'] ?? null)) {
            throw new InvalidArgumentException('頁面資料格式錯誤。');
        }
        $content = json_encode(downloadPage($input['page']),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $save = $MYSQL->prepare('UPDATE SITE_DOWNLOAD_PAGE SET content=?, revision=revision+1 WHERE id=1 AND revision=?');
        $save->execute([$content,$input['revision']]);
        if (!$save->rowCount()) {
            http_response_code(409);
            exit('{"error":"其他人已更新下載頁，請先保留修改內容並重新載入。"}');
        }
        echo json_encode(['revision'=>$input['revision']+1]);
        exit;
    }
    $document = loadDownloadPage($MYSQL);
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    exit(json_encode(['error'=>$e->getMessage()]));
} catch (Throwable $e) {
    error_log('Rank downloads: '.$e->getMessage());
    http_response_code(500);
    exit($post ? '{"error":"寫入失敗，請稍後再試。"}' : '下載資料載入失敗，請稍後再試。');
}
?>
<!doctype html>
<html lang="zh-Hant"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>程式下載｜線上資源</title>
<link rel="stylesheet" href="../renju.css?v=20261109buttons1">
<link rel="stylesheet" href="admin.css?v=20261109buttons1">
<link rel="stylesheet" href="table-tools.css?v=20261024a">
<link rel="stylesheet" href="downloads.css?v=4">
</head><body>
<div class="app">
<?php $rankTopbarActive = 'site-resources'; require __DIR__.'/topbar.php'; ?>
<main class="main">
<form class="panel" id="download-form" data-part="<?= DOWNLOAD_PART ?>" data-limit="<?= DOWNLOAD_LIMIT ?>" data-accept="<?= '.'.implode(',.', DOWNLOAD_TYPES) ?>" data-token="<?= $_SESSION['download_csrf'] ?>">
    <?php $resourceTab = 'downloads'; require __DIR__.'/resource-tabs.php'; ?>
    <div class="panel-head">
        <h2>程式下載</h2>
        <div class="panel-tools">
            <button type="button" class="btn primary" id="add-item">＋ 新增</button>
            <button type="button" class="btn" id="settings">分類及頁面說明</button>
            <a class="btn" href="/program.htm" target="_blank" rel="noopener">查看前台</a>
        </div>
    </div>
        <div id="fields"></div>
        <div class="table-wrap">
            <table class="data resource-draggable" data-reorder-view="downloads" aria-label="程式下載">
                <thead><tr><th data-no-sort="1">排序</th><th>分類</th><th>名稱</th><th>連結網址</th><th>版本</th><th>介紹</th><th>說明</th><th>顯示</th><th>操作</th></tr></thead>
                <tbody></tbody>
            </table>
        </div>
        <div id="empty" class="empty" hidden>目前沒有資料。</div>
</form>
</main>
<div id="status" role="status" hidden></div>
</div>
<template id="drag"><button class="resource-drag-handle" type="button" aria-label="拖曳以調整排序" title="拖曳調整排序"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 7h12M6 12h12M6 17h12"/></svg></button></template>
<template id="edit"><?= rankActionIcon('edit') ?></template>
<template id="up"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 15l7-7 7 7"/></svg></template>
<template id="down"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 9l7 7 7-7"/></svg></template>
<template id="upload"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V3m-6 6 6-6 6 6M4 15v5h16v-5"/></svg></template>
<template id="trash"><?= rankActionIcon('delete') ?></template>
<script id="initial" type="application/json"><?= json_encode($document,JSON_HEX_TAG|JSON_THROW_ON_ERROR) ?></script>
<script src="downloads.js?v=4"></script>
<script src="table-tools.js?v=20261023e"></script>
<script src="bottom-scroll.js?v=20261024a"></script>
<script src="resource-drag.js?v=20261219"></script>
</body></html>
