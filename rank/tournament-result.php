<?php
require_once __DIR__ . '/login.php';
require_once __DIR__ . '/../riftw/tournament-result.php';

$_SESSION['result_csrf'] ??= bin2hex(random_bytes(32));
try {
    $code = tournamentResultCode($_GET['code'] ?? null);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    exit('戰績代碼錯誤');
}
$html = $code ? tournamentResultHtml($MYSQL, $code) : null;
$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$code || !hash_equals($_SESSION['result_csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Forbidden');
    }
    $input = (string)($_POST['html'] ?? '');
    if (trim($input) === '' || !preg_match('//u', $input)) {
        $message = '請輸入非空白 UTF-8 HTML。';
    } elseif (hash('sha256', (string)$html) !== ($_POST['version'] ?? '')) {
        $message = '內容已變更，未儲存。請核對最新內容。';
    } else {
        if ($html === null) {
            $stmt = $MYSQL->prepare('INSERT INTO TOURNAMENT_RESULT (html, code) VALUES (?, ?)');
            $stmt->execute([$input, $code]);
        } else {
            $stmt = $MYSQL->prepare('UPDATE TOURNAMENT_RESULT SET html = ? WHERE code = ? AND html = ?');
            $stmt->execute([$input, $code, $html]);
        }
        $html = tournamentResultHtml($MYSQL, $code);
        $message = $html === $input ? '已儲存' : '儲存結果不符，請重新核對。';
    }
}
?>
<!doctype html>
<html lang="zh-Hant"><meta charset="utf-8">
<title>歷史戰績</title>
<body style="max-width:70rem;margin:2rem auto;padding:0 1rem">
<a href="./?view=tournaments">返回比賽管理</a>
<h1>歷史戰績 HTML</h1>
<form>
<label>比賽的「戰績」代碼 <input name="code" pattern="[0-9]{1,6}" required list="codes" value="<?= $code ?>"></label>
<datalist id="codes">
<?php foreach ($MYSQL->query('SELECT code FROM TOURNAMENT_RESULT ORDER BY code') as $row): ?>
<option value="<?= htmlspecialchars($row['code'], ENT_QUOTES, 'UTF-8') ?>"></option>
<?php endforeach; ?>
</datalist>
<button>開啟或新增</button>
</form>
<?php if ($code): ?>
<h2><?= $html === null ? '新增' : '修改' ?> <?= $code ?></h2>
<p>所有使用此代碼的比賽會同步顯示。原始 HTML 將直接公開，僅可使用可信內容。</p>
<p role="status"><?= $message ?></p>
<form method="post">
<input type="hidden" name="csrf" value="<?= $_SESSION['result_csrf'] ?>">
<input type="hidden" name="version" value="<?= hash('sha256', (string)$html) ?>">
<textarea aria-label="戰績 HTML" name="html" required rows="32" style="width:100%">
<?= htmlspecialchars((string)$html, ENT_QUOTES, 'UTF-8') ?></textarea>
<button>儲存 <?= $code ?></button>
</form>
<?php endif; ?>
</body></html>
