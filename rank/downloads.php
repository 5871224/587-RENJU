<?php
declare(strict_types=1);
require_once __DIR__.'/login.php';
require_once __DIR__.'/action-icons.php';
require_once __DIR__.'/resource-data.php';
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
            echo json_encode(uploadDownloadFile($_FILES['file'] ?? [], (int)($_SERVER['CONTENT_LENGTH'] ?? 0)), JSON_THROW_ON_ERROR);
            exit;
        }
        $raw = file_get_contents('php://input', false, null, 0, 1048577);
        if (strlen($raw) > 1048576) throw new InvalidArgumentException('頁面內容超過 1 MB。');
        $input = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_int($input['revision'] ?? null)) {
            throw new InvalidArgumentException('頁面資料格式錯誤。');
        }
        if (array_key_exists('deleteCategory', $input)) {
            if (!is_string($input['deleteCategory'])) throw new InvalidArgumentException('分類識別碼錯誤。');
            echo json_encode(removeEmptyResourceCategory($MYSQL,$input['revision'],$input['deleteCategory']),JSON_THROW_ON_ERROR);
            exit;
        }
        if (!is_array($input['page'] ?? null)) {
            throw new InvalidArgumentException('頁面資料格式錯誤。');
        }
        echo json_encode(saveResources($MYSQL,$input),JSON_THROW_ON_ERROR);
        exit;
    }
    $document = resourceDocument($MYSQL);
} catch (DownloadUploadTooLarge $e) {
    http_response_code(413);
    exit(json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR));
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    exit(json_encode(['error'=>$e->getMessage()]));
} catch (Throwable $e) {
    error_log('Rank downloads: '.$e->getMessage());
    http_response_code(500);
    exit($post
        ? (isset($_GET['upload']) ? '{"error":"伺服器無法儲存檔案。"}' : '{"error":"寫入失敗，請稍後再試。"}')
        : '線上資源載入失敗，請稍後再試。');
}
?>
<!doctype html>
<html lang="zh-Hant"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>線上資源</title>
<link rel="stylesheet" href="../renju.css?v=20261109buttons1">
<link rel="stylesheet" href="admin.css?v=20261219resource">
<link rel="stylesheet" href="table-tools.css?v=20261024a">
<link rel="stylesheet" href="downloads.css?v=14">
</head><body>
<div class="app">
<?php $rankTopbarActive = 'site-resources'; require __DIR__.'/topbar.php'; ?>
<main class="main">
<form class="panel" id="download-form" data-limit="<?= downloadUploadLimit() ?>" data-accept="<?= '.'.implode(',.', DOWNLOAD_TYPES) ?>" data-token="<?= $_SESSION['download_csrf'] ?>">
    <div class="panel-head">
        <h2>線上資源</h2>
        <div class="panel-tools">
            <button type="button" class="btn" id="add-group">＋ 新增分類</button>
            <button type="button" class="btn primary" id="add-item">＋ 新增項目</button>
        </div>
    </div>
        <div class="table-wrap">
            <table class="data resource-draggable" data-reorder-view="resources" data-flow-actions aria-label="線上資源">
                <thead><tr><th>分類</th><th data-no-sort="1">排序</th><th>名稱</th><th>連結網址</th><th>語言／版本</th><th>介紹</th><th>操作</th></tr></thead>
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
<template id="upload"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V3m-6 6 6-6 6 6M4 15v5h16v-5"/></svg></template>
<template id="save"><?= rankActionIcon('save') ?></template>
<template id="cancel"><?= rankActionIcon('cancel') ?></template>
<template id="trash"><?= rankActionIcon('delete') ?></template>
<script id="initial" type="application/json"><?= json_encode($document,JSON_HEX_TAG|JSON_THROW_ON_ERROR) ?></script>
<script src="table-tools.js?v=20261219scroll"></script>
<script src="bottom-scroll.js?v=20261219flow"></script>
<script src="resource-drag.js?v=20261219d"></script>
<script src="admin-scroll.js?v=1"></script>
<script src="downloads.js?v=16"></script>
</body></html>
