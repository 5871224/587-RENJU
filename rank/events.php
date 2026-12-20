<?php
require_once __DIR__ . '/login.php';
require_once __DIR__ . '/tournament-info.php';
require_once dirname(__DIR__) . '/site-content-lib.php';

function eventEsc($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function eventVersion(array $event): string {
    return hash('sha256', json_encode($event, JSON_THROW_ON_ERROR));
}
$_SESSION['event_csrf'] ??= bin2hex(random_bytes(32));
$id = (int)($_GET['id'] ?? 0);
try {
    $event = $id ? tournamentEvent($MYSQL, $id) : ['賽標'=>'', '比賽資訊'=>null];
} catch (RuntimeException $e) {
    http_response_code(404);
    exit('找不到指定賽事。');
}
$label = $event['賽標'];
$html = $event['比賽資訊'];
$message = isset($_GET['saved']) ? '已儲存賽事。' : '';
$version = eventVersion($event);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['event_csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Forbidden');
    }
    $label = trim((string)($_POST['label'] ?? ''));
    $html = (string)($_POST['html'] ?? '');
    $version = (string)($_POST['version'] ?? '');
    try {
        if ($label === '' || mb_strlen($label, 'UTF-8') > 255) throw new RuntimeException('請填寫 1～255 字的賽事名稱。');
        if (!hash_equals(eventVersion($event), $version)) throw new RuntimeException('資料已更新，請重新載入。');
        $clean = eventInfoHtml($html);
        if ($id) {
            $stmt = $MYSQL->prepare('UPDATE UI_TOURNAMENT_EVENT SET 賽標=?,比賽資訊=? WHERE event_id=? AND 賽標=? AND 比賽資訊 <=> ?');
            $stmt->execute([$label, $clean, $id, $event['賽標'], $event['比賽資訊']]);
            if (!$stmt->rowCount() && eventVersion(tournamentEvent($MYSQL, $id)) !== $version) {
                throw new RuntimeException('資料已更新，請重新載入。');
            }
            syncEventLegacy($MYSQL, $id);
        } else {
            $MYSQL->prepare('INSERT INTO UI_TOURNAMENT_EVENT (賽標,比賽資訊) VALUES (?,?)')->execute([$label, $clean]);
            $id = (int)$MYSQL->lastInsertId();
        }
        header('Location: events.php?id=' . $id . '&saved=1');
        exit;
    } catch (PDOException $e) {
        $message = $e->getCode() === '23000' ? '已有相同的賽事名稱，請選擇原賽事。' : '寫入時發生錯誤，請重新核對資料。';
        error_log('Tournament event update: ' . $e->getCode());
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
}
$events = $MYSQL->query('SELECT e.event_id,e.賽標,COUNT(t.賽號) AS groups_count FROM UI_TOURNAMENT_EVENT e
    LEFT JOIN UI_TOURNAMENT t ON t.event_id=e.event_id GROUP BY e.event_id,e.賽標 ORDER BY e.event_id DESC');
?>
<!doctype html>
<html lang="zh-Hant"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>賽事管理</title>
<style>body{max-width:54rem;margin:2rem auto;padding:0 1rem;font:16px/1.6 system-ui;color:#183047}input,textarea,select{width:100%;box-sizing:border-box;padding:.6rem;font-size:1rem}label{display:block;margin:1rem 0}button{padding:.6rem 1rem;background:#176b72;color:white;border:0;border-radius:5px}a{color:#175987}</style>
<a href="./?view=tournaments">返回比賽組別</a>　<a href="events.php">新增賽事</a>
<h1>賽事管理</h1>
<form method="get">
<label>選擇賽事<select name="id">
<option value="0">新增賽事</option>
<?php foreach ($events as $row): ?>
<option value="<?= (int)$row['event_id'] ?>" <?= $id === (int)$row['event_id'] ? 'selected' : '' ?>><?= eventEsc($row['賽標']) ?>（<?= (int)$row['groups_count'] ?> 組）</option>
<?php endforeach; ?>
</select></label><button>開啟</button></form>
<h2><?= $id ? '編輯賽事 #' . $id : '新增賽事' ?></h2>
<p role="status"><?= eventEsc($message) ?></p>
<form method="post">
<input type="hidden" name="csrf" value="<?= $_SESSION['event_csrf'] ?>">
<input type="hidden" name="version" value="<?= eventEsc($version) ?>">
<label>賽事名稱<input name="label" value="<?= eventEsc($label) ?>" maxlength="255" required></label>
<label>共用比賽資訊（支援基本 HTML 及表格）<textarea name="html" rows="14"><?= eventEsc($html) ?></textarea></label>
<p>修改會套用到本賽事所有組別。資訊留空時，各組沿用原有歷史戰績。</p>
<button>儲存賽事</button>
</form></html>
