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
<title>下載管理｜台灣連珠排名管理</title>
<link rel="stylesheet" href="../renju.css?v=20261109buttons1">
<link rel="stylesheet" href="admin.css?v=20261109buttons1">
<link rel="stylesheet" href="downloads.css?v=3">
</head><body>
<?php $rankTopbarActive = 'downloads'; require __DIR__.'/topbar.php'; ?>
<main class="main" id="editor">
    <div class="hero"><h1>下載管理</h1><a class="btn" href="/program.htm" target="_blank" rel="noopener">查看前台</a></div>
    <form id="download-form" data-part="<?= DOWNLOAD_PART ?>" data-limit="<?= DOWNLOAD_LIMIT ?>" data-accept="<?= '.'.implode(',.', DOWNLOAD_TYPES) ?>" data-token="<?= $_SESSION['download_csrf'] ?>">
        <div id="fields"></div>
        <div class="download-actions">
            <button class="btn" type="button" id="add-group">新增分類</button>
            <span role="status" id="status"></span>
            <button class="btn primary" type="submit">儲存變更</button>
        </div>
    </form>
</main>
<template id="up"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 15l7-7 7 7"/></svg></template>
<template id="down"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 9l7 7 7-7"/></svg></template>
<template id="upload"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V3m-6 6 6-6 6 6M4 15v5h16v-5"/></svg></template>
<template id="trash"><?= rankActionIcon('delete') ?></template>
<script id="initial" type="application/json"><?= json_encode($document,JSON_HEX_TAG|JSON_THROW_ON_ERROR) ?></script>
<script src="downloads.js?v=3"></script>
</body></html>
