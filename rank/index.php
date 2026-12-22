<?php
require_once __DIR__ . '/login.php';
require_once __DIR__ . '/tournament-info.php';
require_once __DIR__ . '/history-fields.php';
require_once __DIR__ . '/swiss-lib.php';
require_once __DIR__ . '/swiss-sequence.php';
require_once __DIR__ . '/action-icons.php';
require_once __DIR__ . '/server-pagination.php';
require_once dirname(__DIR__) . '/site-content-lib.php';

function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}
function qi(string $identifier): string {
    return '`' . str_replace('`', '``', $identifier) . '`';
}
function encodeRowKey(array $row, array $primaryKeys): string {
    $key = [];
    if (isset($row['event_id'])) $key['event_id'] = (int)$row['event_id'];
    if (array_key_exists('比賽資訊', $row)) $key['infoHash'] = hash('sha256', trim((string)$row['比賽資訊']));
    foreach ($primaryKeys as $column) $key[$column] = $row[$column] ?? null;
    return rtrim(strtr(base64_encode(json_encode($key, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
}
function decodeRowKey(string $token): array {
    $token = strtr($token, '-_', '+/');
    $pad = strlen($token) % 4;
    if ($pad) $token .= str_repeat('=', 4 - $pad);
    $decoded = base64_decode($token, true);
    if ($decoded === false) return [];
    $value = json_decode($decoded, true);
    return is_array($value) ? $value : [];
}
function inputTypeForColumn(string $type): string {
    $t = strtolower($type);
    if (str_starts_with($t, 'datetime') || str_starts_with($t, 'timestamp')) return 'datetime-local';
    if (str_starts_with($t, 'date')) return 'date';
    if (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double)/', $t)) return 'number';
    return 'text';
}
function normalizeFieldValue($value, array $meta) {
    if (is_array($value)) $value = '';
    $value = (string)$value;
    if ($value === '' && (($meta['Null'] ?? 'NO') === 'YES')) return null;
    return $value;
}
function listUrl(string $view, string $q = '', string $searchField = '', array $extra = []): string {
    $params = ['view' => $view];
    $sourceView = (string)($_POST['view'] ?? $_GET['view'] ?? '');
    if ($sourceView === $view && $view !== 'dashboard' && $view !== 'rating-tools') {
        foreach (['f', 'sort', 'dir', 'p'] as $key) {
            $value = $_POST[$key] ?? $_GET[$key] ?? null;
            if (is_string($value) && $value !== '') $params[$key] = $value;
        }
    }
    if ($q !== '') $params['q'] = $q;
    if ($searchField !== '') $params['field_search'] = $searchField;
    foreach ($extra as $key => $value) {
        if ($value !== null && $value !== '') $params[$key] = $value;
    }
    return '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}
function adminColumnLabel(string $table, string $column): string {
    if ($table === 'TOURNAMENT') return ['event_id'=>'所屬賽事','賽名'=>'比賽組別'][$column] ?? $column;
    if (in_array($table, ['GAME','RANK'], true) && $column === '比賽') return '賽號';
    if ($table === 'DEN' && $column === '段位') return '段級';
    if ($table === 'SITE_RESOURCE') {
        return ['id'=>'編號','category'=>'分類','title'=>'名稱','url'=>'連結網址','language'=>'語言','description_html'=>'介紹','sort_order'=>'排序','is_visible'=>'顯示'][$column] ?? $column;
    }
    if ($table === 'SITE_RULE_ITEM') {
        return ['id'=>'編號','page_slug'=>'分類','title'=>'規則名稱','content_text'=>'規則內容','sort_order'=>'排序','is_visible'=>'顯示'][$column] ?? $column;
    }
    if ($table !== 'SITE_NOTICE') return $column;
    static $labels = [
        'id' => '編號',
        'notice_date' => '日期',
        'type' => '類型',
        'title' => '訊息內容',
        'url' => '連結網址',
        'tour_id' => '關聯賽號',
        'is_visible' => '是否顯示',
        'is_pinned' => '是否置頂',
        'sort_order' => '排序',
    ];
    return $labels[$column] ?? $column;
}
function siteNoticeFieldOptions(string $column): ?array {
    static $options = [
        'type' => [
            'UPDATE' => '網站更新',
            'TOURNAMENT' => '比賽資訊',
            'NEWS' => '一般消息',
        ],
        'is_visible' => [
            '1' => '顯示',
            '0' => '隱藏',
        ],
        'is_pinned' => [
            '0' => '一般',
            '1' => '置頂',
        ],
    ];
    return $options[$column] ?? null;
}
function siteContentFieldOptions(string $table, string $column): ?array {
    if ($table === 'DEN' && $column === '段位') return $GLOBALS['gradeOptions'];
    if ($table === 'TOURNAMENT' && $column === 'event_id') return $GLOBALS['eventOptions'];
    if ($table === 'SITE_NOTICE') return siteNoticeFieldOptions($column);
    if ($column === 'is_visible' && in_array($table, ['SITE_RESOURCE', 'SITE_RULE_ITEM'], true)) return ['1'=>'顯示','0'=>'隱藏'];
    if ($table === 'SITE_RESOURCE' && $column === 'category') return ['learning'=>'學習網站','playing'=>'下棋網站'];
    if ($table === 'SITE_RULE_ITEM' && $column === 'page_slug') return ['rulehome'=>'行棋規則','renju-rule'=>'禁手開局規則','gomoku-rule'=>'無禁開局規則','other'=>'其他玩法'];
    return null;
}
function siteContentNormalizeField(string $table, string $column, $value) {
    if (!in_array($table, ['SITE_RESOURCE', 'SITE_RULE_ITEM'], true)) return $value;
    if ($table === 'SITE_RULE_ITEM' && $column === 'content_text') return str_replace(["\r\n", "\r"], "\n", (string)$value);
    if ($column === 'description_html' && $table === 'SITE_RESOURCE') return siteContentSanitizeHtml((string)$value);
    if ($table === 'SITE_RESOURCE' && $column === 'url' && !siteContentSafeUrl((string)$value, false)) {
        throw new RuntimeException('連結網址只能使用 http:// 或 https://。');
    }
    if ($table === 'SITE_RULE_ITEM' && $column === 'page_slug' && !in_array((string)$value, ['rulehome','renju-rule','gomoku-rule','other'], true)) {
        throw new RuntimeException('請選擇正確的規則分類。');
    }
    return $value;
}
function adminCellValue(string $table, string $column, $value): string {
    if ($table === 'GAME' && $column === '對局類型') return $value === 'bye' ? '輪空' : '一般對局';
    if ($table === 'MEIJIN' && in_array($column, ['衛冕者','挑戰者','名人'], true)) {
        if (!$value) return '—';
        return ($GLOBALS['roleNames'][$value] ?? '') . '（' . $value . '）';
    }
    if ($column === '賽號' && !$value && in_array($table, ['DEN','SUMMARY'], true)) return '未對應';
    if ($column === '比賽資訊') return trim((string)$value) === '' ? '' : '已設定';
    if ($table === 'SITE_RULE_ITEM' && $column === 'content_text') return (string)$value;
    if ($column === 'description_html' && $table === 'SITE_RESOURCE') {
        return mb_strimwidth(trim(strip_tags((string)$value)), 0, 100, '…', 'UTF-8');
    }
    $option = siteContentFieldOptions($table, $column);
    if ($option !== null && isset($option[(string)$value])) return $option[(string)$value];
    if ($table === 'SITE_NOTICE') {
        $options = siteNoticeFieldOptions($column);
        $key = (string)$value;
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
    }
    return (string)$value;
}
function ensureSiteNoticeTable(PDO $db): void {
    $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `SITE_NOTICE` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '流水編號',
  `notice_date` DATE NOT NULL COMMENT '首頁顯示日期',
  `type` ENUM('UPDATE','TOURNAMENT','NEWS') NOT NULL DEFAULT 'UPDATE' COMMENT '訊息類型',
  `title` VARCHAR(255) NOT NULL COMMENT '首頁顯示文字',
  `url` VARCHAR(500) DEFAULT NULL COMMENT '一般訊息連結網址',
  `tournament_id` INT DEFAULT NULL COMMENT '關聯賽事編號',
  `is_visible` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '1=顯示，0=隱藏',
  `is_pinned` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1=置頂，0=一般',
  `sort_order` INT NOT NULL DEFAULT 0 COMMENT '同日期自訂排序，數字大者優先',
  PRIMARY KEY (`id`),
  KEY `idx_site_notice_list` (`is_visible`,`type`,`is_pinned`,`notice_date`,`sort_order`),
  KEY `idx_site_notice_tour` (`tournament_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='網站首頁更新與比賽訊息'
SQL);
}

$views = [
    'players' => ['title' => '棋士', 'table' => 'PLAYER', 'desc' => '棋士基本資料'],
    'tournaments' => ['title' => '比賽組別', 'table' => 'TOURNAMENT', 'desc' => '修改賽號會同步更新關聯資料，舊網址不會轉址。'],
    'games' => ['title' => '對局', 'table' => 'GAME', 'desc' => '輪空請留空 P1，將棋士代號填入 P2，備註填「輪空」。'],
    'ranking' => ['title' => '排名', 'table' => 'RANK', 'desc' => '歷次排名資料'],
    'den' => ['title' => '段級', 'table' => 'DEN', 'desc' => '姓名與段數自動帶入。賽號留空表示未對應列表內的比賽。'],
    'history' => ['title' => '歷程', 'table' => 'SUMMARY', 'desc' => '姓名依棋士代號帶入，沒有對應比賽時賽號留空。'],
    'meijin' => ['title' => '名人', 'table' => 'MEIJIN', 'desc' => '三個角色分別填寫棋士代號，衛冕者與挑戰者可留空。'],
    'site-notices' => ['title' => '首頁訊息', 'table' => 'SITE_NOTICE', 'desc' => '首頁更新、比賽訊息與一般消息'],
    'site-resources' => ['title' => '線上資源', 'table' => 'SITE_RESOURCE', 'desc' => '學習網站與下棋網站的連結、語言、介紹及排序'],
    'site-rules' => ['title' => '規則內容', 'table' => 'SITE_RULE_ITEM', 'desc' => '行棋規則與開局規則的兩層樹狀管理'],
];
$ratingTools = [
    'latest' => ['title' => '最新試算', 'file' => 'rating-latest.php'],
    'review' => ['title' => '差異與驗證', 'file' => 'rating-review.php'],
    'renjunet' => ['title' => '世界 Elo', 'file' => 'renjunet-elo-embed.php'],
];

$view = isset($_POST['view']) ? (string)$_POST['view'] : (isset($_GET['view']) ? (string)$_GET['view'] : 'players');
if ($view === 'downloads' || $view === 'site-resources') {
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($view === 'downloads' || isset($_GET['tab']))) {
        header('Location: ./?view=site-resources');
        exit;
    }
    require __DIR__.'/downloads.php';
    exit;
}
if ($view === 'dashboard') $view = 'players';
$q = trim((string)($_POST['q'] ?? $_GET['q'] ?? ''));
$searchField = trim((string)($_POST['field_search'] ?? $_GET['field_search'] ?? ''));
$tool = trim((string)($_GET['tool'] ?? 'review'));
$legacyRatingTools = ['recalculate' => 'history', 'check' => 'check', 'final-diff' => 'final'];
if (isset($legacyRatingTools[$tool])) {
    if (!isset($_GET['section'])) $_GET['section'] = $legacyRatingTools[$tool];
    $tool = 'review';
}
if (!isset($ratingTools[$tool])) $tool = 'review';
if (empty($_SESSION['rank_rebuild_csrf'])) $_SESSION['rank_rebuild_csrf'] = bin2hex(random_bytes(32));

$error = '';
$message = '';
if (!empty($_SESSION['rank_rebuild_flash'])) { $message = (string)$_SESSION['rank_rebuild_flash']; unset($_SESSION['rank_rebuild_flash']); }
elseif (isset($_GET['saved'])) $message = '資料已更新。';
elseif (isset($_GET['created'])) $message = '資料已新增。';
elseif (isset($_GET['deleted'])) $message = '資料已刪除。';
elseif (isset($_GET['reordered'])) $message = '排序已儲存。';
elseif (isset($_GET['shifted'])) {
    $after = max(0, (int)($_GET['after'] ?? 0));
    $message = '已在賽號 ' . $after . ' 後空出賽號 ' . ($after + 1) . '，後續賽號與關聯資料均已後移 1。';
} elseif (isset($_GET['already_empty'])) {
    $emptyNo = max(0, (int)($_GET['already_empty'] ?? 0));
    $message = '賽號 ' . $emptyNo . ' 原本就是空號，未做任何修改。';
}

$rows = [];
$columns = [];
$columnMeta = [];
$primaryKeys = [];
$editRow = null;
$editToken = trim((string)($_GET['edit'] ?? ''));
$isNew = isset($_GET['new']) && $_GET['new'] === '1';
$current = null;
$newDefaults = [];
$serverPaged = isset($views[$view]);
$serverFilters = [];
$serverTotal = 0;
$serverPage = 1;
$serverLimit = 100;
$serverSort = -1;
$serverDir = 'desc';

try {
    // Initialize only the schema required by this page, not unrelated tables.
    if ($view === 'site-notices') ensureSiteNoticeTable($MYSQL);
    try {
        if (in_array($view, ['site-resources', 'site-rules'], true)) siteContentEnsureTables($MYSQL);
    } catch (Throwable $contentError) {
        error_log('site-content initialization: ' . $contentError->getMessage());
        // 網站內容尚未建好時，不影響原有排名、比賽與首頁訊息管理。
        if (in_array($view, ['site-resources', 'site-rules'], true)) {
            throw new RuntimeException('網站內容資料表暫時無法使用，請檢查 PHP DOM 與 MySQL 建表權限。', 0, $contentError);
        }
        unset($views['site-resources'], $views['site-rules']);
    }

    if ($view === 'rating-tools' && $_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'rebuild_rank') {
        if ($tool !== 'review') throw new RuntimeException('正式排名只能從台灣排名重算檢查執行。');
        $csrf = (string)($_POST['csrf'] ?? '');
        if ($csrf === '' || !hash_equals((string)$_SESSION['rank_rebuild_csrf'], $csrf)) {
            throw new RuntimeException('驗證碼失效，請重新整理頁面後再執行。');
        }
        require_once __DIR__ . '/lib/rating.php';
        $preview = (string)($_POST['preview'] ?? '');
        if ($preview === '' || !isset($_POST['confirm_rank'])) throw new RuntimeException('請先核對試算版本並確認重建。');
        $rankRebuild = rrRebuildRankTable($MYSQL, $preview);
        $_SESSION['rank_rebuild_flash'] = '正式 RANK 已重建 ' . number_format((int)$rankRebuild['rows']) .
            ' 筆，同步更新 GAME 起始分數 ' . number_format((int)$rankRebuild['game_rows']) .
            ' 局；更新前資料保留在 ' . $rankRebuild['backup_table'] . ' 與 ' .
            $rankRebuild['game_backup_table'] . '。';
        header('Location: ' . listUrl('rating-tools', '', '', ['tool'=>'review','section'=>'history','rebuilt'=>1]));
        exit;
    }

    if ($view === 'rating-tools') {
        // 等級分工具內容在下方直接整合；只有尚未整合的工具使用明確的嵌入入口。
    } elseif ($view === 'site-rules') {
        require_once __DIR__ . '/rule-tree-admin.php';
        rankRuleTreeHandlePost($MYSQL, (string)$_SESSION['rank_rebuild_csrf']);
        $current = $views[$view];
        $ruleTreeRows = rankRuleTreeRows($MYSQL);
        $ruleTreeSections = siteContentRuleTreeSections($MYSQL);
    } elseif (isset($views[$view])) {
        $current = $views[$view];
        $table = $current['table'];
        if ($table === 'DEN') {
            $labels = array_keys(historyGrades($MYSQL));
            $gradeOptions = array_combine($labels, $labels);
        }
        if ($table === 'MEIJIN') {
            $roleNames = $MYSQL->query('SELECT player_id,player_name FROM PLAYER')->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach (swissTableColumns($MYSQL, $table) as $meta) {
            $columns[] = $meta['Field'];
            $columnMeta[$meta['Field']] = $meta;
            if (($meta['Key'] ?? '') === 'PRI') $primaryKeys[] = $meta['Field'];
        }
        if ($table === 'TOURNAMENT') {
            $eventOptions = [''=>'請選擇賽事'] + $MYSQL->query('SELECT event_id, 賽標 FROM UI_TOURNAMENT_EVENT ORDER BY event_id DESC')->fetchAll(PDO::FETCH_KEY_PAIR);
            $columns = ['賽號','event_id','賽名','開始','結束','棋譜','戰績','比賽資訊','戰績表','等級','地點','規則','賽制'];
            if ($searchField === '賽標') $searchField = 'event_id';
        }
        if ($table === 'DEN') $columns = ['序號','代號','姓名','原因','段位','段數','賽號','日期'];
        if ($table === 'SUMMARY') $columns = ['序號','日期','賽號','代號','姓名','摘要','頭銜'];
        if (in_array($table, ['DEN','SUMMARY'], true)) $writeColumns = array_keys($columnMeta);
        if ($table === 'SITE_RULE_ITEM') $columns = ['id','page_slug','title','content_text','sort_order','is_visible'];
        if (!$primaryKeys && $table === 'SUMMARY' && isset($columnMeta['序號'])) $primaryKeys[] = '序號';
        if (!$primaryKeys) throw new RuntimeException($table . ' 沒有主鍵，無法安全修改資料。');

        if ($searchField !== '' && !in_array($searchField, $columns, true)) $searchField = '';

        if ($isNew && isset($columnMeta['序號']) && !in_array($table, ['DEN', 'SUMMARY'], true)) {
            $newDefaults['序號'] = (string)((int)$MYSQL->query(
                'SELECT COALESCE(MAX(' . qi('序號') . '),0)+1 FROM ' . qi(rankUiTable($table))
            )->fetchColumn());
        }
        if ($isNew && $table === 'PLAYER' && isset($columnMeta['姓名'])) {
            $prefillName = trim((string)($_GET['name'] ?? ''));
            if ($prefillName !== '') $newDefaults['姓名'] = mb_substr($prefillName, 0, 255, 'UTF-8');
        }
        if ($isNew && in_array($table, ['SITE_RESOURCE','SITE_RULE_ITEM'], true)) {
            $newDefaults['is_visible'] = '1';
            $newDefaults['sort_order'] = (string)((int)$MYSQL->query('SELECT COALESCE(MAX(sort_order),0)+1 FROM ' . qi(rankUiTable($table)))->fetchColumn());
            if ($table === 'SITE_RESOURCE') $newDefaults['category'] = 'learning';
            if ($table === 'SITE_RULE_ITEM') $newDefaults['page_slug'] = 'rulehome';
        }
        if ($isNew && $table === 'SITE_NOTICE') {
            $newDefaults['notice_date'] = $rankToday;
            $newDefaults['type'] = 'UPDATE';
            $newDefaults['is_visible'] = '1';
            $newDefaults['is_pinned'] = '0';
            $newDefaults['sort_order'] = '0';
        }

        // Keep an invalid inline addition visible with the submitted values.
        if ($isNew && ($_POST['action'] ?? '') === 'create' && isset($_POST['field']) && is_array($_POST['field'])) {
            foreach ($columns as $column) {
                if (isset($_POST['field'][$column]) && is_scalar($_POST['field'][$column])) {
                    $newDefaults[$column] = (string)$_POST['field'][$column];
                }
            }
        }

        $action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
        if ($action !== '' && in_array($table, ['SITE_RESOURCE','SITE_RULE_ITEM','TOURNAMENT'], true)) {
            $csrf = (string)($_POST['csrf'] ?? '');
            if ($csrf === '' || !hash_equals((string)$_SESSION['rank_rebuild_csrf'], $csrf)) {
                throw new RuntimeException('表單驗證已失效，請重新整理頁面。');
            }
        }

        if (($action === 'reorder_resources' && $table === 'SITE_RESOURCE') ||
            ($action === 'reorder_rules' && $table === 'SITE_RULE_ITEM')) {
            header('Content-Type: application/json; charset=UTF-8');
            try {
                $category = (string)($_POST['category'] ?? '');
                $rawIds = $_POST['ids'] ?? null;
                $allowedGroups = $table === 'SITE_RESOURCE' ? ['learning','playing'] : ['rulehome','renju-rule','gomoku-rule','other'];
                $groupColumn = $table === 'SITE_RESOURCE' ? 'category' : 'page_slug';
                if (!in_array($category, $allowedGroups, true) || !is_array($rawIds) || !$rawIds) {
                    throw new RuntimeException('排序資料格式不正確。');
                }
                $ids = [];
                foreach ($rawIds as $value) {
                    if (!is_scalar($value) || !preg_match('/^[1-9][0-9]*$/D', (string)$value)) {
                        throw new RuntimeException('資料編號無效。');
                    }
                    $ids[] = (int)$value;
                }
                if (count($ids) !== count(array_unique($ids))) throw new RuntimeException('排序項目不可重複。');
                $MYSQL->beginTransaction();
                $stmtCurrent = $MYSQL->prepare('SELECT id FROM ' . qi(rankUiTable($table)) . ' WHERE ' . qi($groupColumn) . '=? ORDER BY sort_order,id FOR UPDATE');
                $stmtCurrent->execute([$category]);
                $existing = array_map('intval', $stmtCurrent->fetchAll(PDO::FETCH_COLUMN));
                // A paginated view submits only the visible rows of this category.
                // Replace those slots in the complete order without moving unseen records.
                $submittedSet = array_fill_keys($ids, true);
                $matched = array_values(array_filter($existing, static fn(int $id): bool => isset($submittedSet[$id])));
                $expected = $matched;
                $submitted = $ids;
                sort($expected, SORT_NUMERIC);
                sort($submitted, SORT_NUMERIC);
                if (!$matched || $expected !== $submitted) {
                    throw new RuntimeException('排序項目與目前資料不符，請重新整理後再試。');
                }
                $next = 0;
                foreach ($existing as &$storedId) {
                    if (isset($submittedSet[$storedId])) $storedId = $ids[$next++];
                }
                unset($storedId);
                $stmtUpdate = $MYSQL->prepare('UPDATE ' . qi(rankUiTable($table)) . ' SET sort_order=? WHERE id=? AND ' . qi($groupColumn) . '=?');
                foreach ($existing as $index => $id) $stmtUpdate->execute([($index + 1) * 10, $id, $category]);
                $MYSQL->commit();
                echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
            } catch (Throwable $reorderError) {
                if ($MYSQL->inTransaction()) $MYSQL->rollBack();
                http_response_code(409);
                echo json_encode(['error' => $reorderError->getMessage()], JSON_UNESCAPED_UNICODE);
            }
            exit;
        }

        if ($action === 'shift_tournament_number') {
            if ($view !== 'tournaments') throw new RuntimeException('只有比賽資料頁可以執行空出賽號。');
            $after = filter_var($_POST['after_tour'] ?? null, FILTER_VALIDATE_INT);
            if ($after === false || $after === null || $after < 1) throw new RuntimeException('請輸入正確的賽號。');
            require_once __DIR__ . '/tournament-number.php';
            if (!changeTournamentNumber($MYSQL, $after, null)) {
                header('Location: ' . listUrl('tournaments', '', '', ['already_empty' => $after + 1]));
                exit;
            }
            header('Location: ' . listUrl('tournaments', '', '', ['shifted' => 1, 'after' => $after]));
            exit;
        }

        if ($table === 'TOURNAMENT' && in_array($action, ['create','update','delete'], true)) {
            $input = $action === 'delete' ? [] : (array)($_POST['field'] ?? []);
            $key = $action === 'create' ? [] : decodeRowKey((string)($_POST['original'] ?? ''));
            if ($action !== 'create' && !isset($key['賽號'])) throw new RuntimeException('缺少原始賽號。');
            require_once __DIR__ . '/transactions.php';
            rankRequireCascades($MYSQL);
            $MYSQL->beginTransaction();
            $MYSQL->query('SELECT 賽號 FROM UI_TOURNAMENT FOR UPDATE')->closeCursor();
            $infoChange = tournamentInfoChange($MYSQL, $input, $key, $action === 'delete');
        }

        if ($action === 'create') {
            $fields = isset($_POST['field']) && is_array($_POST['field']) ? $_POST['field'] : [];
            if (in_array($table, ['DEN','SUMMARY','MEIJIN'], true)) {
                $fields = historyFields($MYSQL, $table, $fields, []);
            }
            if ($table === 'GAME' && isset($columnMeta['對局編號'])) {
                $fields = rankGameFields($fields);
                $writeColumns = array_diff($columns, ['對局編號','對局類型']);
            }
            if (in_array($table, ['SITE_RESOURCE','SITE_RULE_ITEM'], true)) {
                $groupField = $table === 'SITE_RESOURCE' ? 'category' : 'page_slug';
                $category = (string)($fields[$groupField] ?? '');
                $allowed = $table === 'SITE_RESOURCE' ? ['learning','playing'] : ['rulehome','renju-rule','gomoku-rule','other'];
                if (!in_array($category, $allowed, true)) throw new RuntimeException('請選擇正確的分類。');
                $next = $MYSQL->prepare('SELECT COALESCE(MAX(sort_order),0)+10 FROM ' . qi(rankUiTable($table)) . ' WHERE ' . qi($groupField) . '=?');
                $next->execute([$category]);
                $fields['sort_order'] = (int)$next->fetchColumn();
            }

            if (in_array($table, ['DEN', 'SUMMARY'], true)) {
                $values = [];
                foreach ($columns as $column) {
                    if ($column === '序號') continue;
                    $meta = $columnMeta[$column] ?? [];
                    $raw = $fields[$column] ?? '';
                    if (($meta['Extra'] ?? '') === 'auto_increment' && (string)$raw === '') continue;
                    $values[$column] = normalizeFieldValue($raw, $meta);
                }
                if (trim((string)($values['日期'] ?? '')) === '') {
                    throw new RuntimeException($table === 'DEN' ? '段級資料必須填寫日期。' : '歷程資料必須填寫日期。');
                }
                try {
                    $MYSQL->beginTransaction();
                    swissInsertChronological($MYSQL, $table, $values);
                    $MYSQL->commit();
                } catch (Throwable $insertError) {
                    if ($MYSQL->inTransaction()) $MYSQL->rollBack();
                    throw $insertError;
                }
                header('Location: ' . listUrl($view, $q, $searchField, ['created' => 1]));
                exit;
            }

            if (isset($columnMeta['序號']) && trim((string)($fields['序號'] ?? '')) === '') {
                $fields['序號'] = (string)((int)$MYSQL->query(
                    'SELECT COALESCE(MAX(' . qi('序號') . '),0)+1 FROM ' . qi(rankUiTable($table))
                )->fetchColumn());
            }
            if ($table === 'TOURNAMENT') {
                $fields['event_id'] = $infoChange['event']['event_id'];
                $fields['賽標'] = $infoChange['event']['賽標'];
                unset($fields['比賽資訊']);
                $writeColumns = array_keys($columnMeta);
            }
            $insertColumns = [];
            $placeholders = [];
            $params = [];
            foreach ($writeColumns ?? $columns as $column) {
                $meta = $columnMeta[$column] ?? [];
                $raw = $fields[$column] ?? '';
                if (($meta['Extra'] ?? '') === 'auto_increment' && (string)$raw === '') continue;
                $insertColumns[] = qi($column);
                $placeholders[] = '?';
                $params[] = normalizeFieldValue(siteContentNormalizeField($table, $column, $raw), $meta);
            }
            if (!$insertColumns) throw new RuntimeException('沒有可新增的欄位。');
            $stmtInsert = $MYSQL->prepare(
                'INSERT INTO ' . qi(rankUiTable($table)) . ' (' . implode(',', $insertColumns) . ') VALUES (' . implode(',', $placeholders) . ')'
            );
            $stmtInsert->execute($params);
            if ($table === 'TOURNAMENT') {
                saveTournamentInfo($MYSQL, $infoChange);
                $MYSQL->commit();
            }
            header('Location: ' . listUrl($view, $q, $searchField, ['created' => 1]));
            exit;
        }

        if ($action === 'update') {
            $original = decodeRowKey((string)($_POST['original'] ?? ''));
            foreach ($primaryKeys as $pk) {
                if (!array_key_exists($pk, $original)) throw new RuntimeException('缺少原始主鍵：' . $pk);
            }
            $fields = isset($_POST['field']) && is_array($_POST['field']) ? $_POST['field'] : [];
            if (in_array($table, ['DEN','SUMMARY','MEIJIN'], true)) {
                $fields = historyFields($MYSQL, $table, $fields, $original);
            }
            if ($table === 'GAME' && isset($columnMeta['對局編號'])) {
                $fields = rankGameFields($fields);
                $writeColumns = array_diff($columns, ['對局編號','對局類型']);
            }

            // 舊版快取的 pagination.js 會提交畫面上的中文欄名與選項文字。
            // 保留相容性，避免部署期間新 PHP 與舊 JavaScript 混用時無法儲存。
            if ($table === 'SITE_NOTICE') {
                foreach ($columns as $column) {
                    $label = adminColumnLabel($table, $column);
                    if (!array_key_exists($column, $fields) && array_key_exists($label, $fields)) {
                        $fields[$column] = $fields[$label];
                    }
                }
                // SITE_NOTICE 的自動編號只用於 WHERE，不允許變更主鍵。
                unset($fields['id']);
            }

            if (in_array($table, ['SITE_RESOURCE','SITE_RULE_ITEM'], true)) unset($fields['id']);
            if (in_array($table, ['SITE_RESOURCE','SITE_RULE_ITEM'], true)) unset($fields['sort_order']);
            if ($table === 'TOURNAMENT') {
                unset($fields['比賽資訊']);
                $fields['event_id'] = $infoChange['event']['event_id'];
                $fields['賽標'] = $infoChange['event']['賽標'];
                if ($infoChange['old'] !== (int)$fields['event_id']) $fields['比賽資訊'] = '';
                $writeColumns = array_keys($columnMeta);
            }
            $sets = [];
            $params = [];
            foreach ($writeColumns ?? $columns as $column) {
                if (!array_key_exists($column, $fields)) continue;
                $value = $fields[$column];
                if ($table === 'SITE_NOTICE' && !is_array($value)) {
                    $options = siteNoticeFieldOptions($column);
                    if ($options !== null) {
                        foreach ($options as $dbValue => $displayText) {
                            if ((string)$value === (string)$displayText) {
                                $value = (string)$dbValue;
                                break;
                            }
                        }
                    }
                }
                $sets[] = qi($column) . '=?';
                $params[] = normalizeFieldValue(siteContentNormalizeField($table, $column, $value), $columnMeta[$column] ?? []);
            }
            if (!$sets) throw new RuntimeException('沒有可更新的欄位。');
            $where = [];
            foreach ($primaryKeys as $pk) {
                $where[] = qi($pk) . ' <=> ?';
                $params[] = $original[$pk];
            }
            $stmtUpdate = $MYSQL->prepare(
                'UPDATE ' . qi(rankUiTable($table)) . ' SET ' . implode(',', $sets) . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
            );
            if ($table === 'TOURNAMENT' && array_key_exists('賽號', $fields) && (string)$fields['賽號'] !== (string)$original['賽號']) {
                $newNumber = filter_var($fields['賽號'], FILTER_VALIDATE_INT);
                if (!$newNumber || $newNumber < 1) throw new RuntimeException('請輸入有效的正整數賽號。');
                // 改號後以新主鍵儲存同一張表單的其餘欄位。
                $params[count($params) - 1] = $newNumber;
                require_once __DIR__ . '/tournament-number.php';
                changeTournamentNumber($MYSQL, (int)$original['賽號'], $newNumber, static fn() => $stmtUpdate->execute($params));
            } else {
                $stmtUpdate->execute($params);
            }
            if ($table === 'TOURNAMENT') {
                saveTournamentInfo($MYSQL, $infoChange);
                $MYSQL->commit();
            }
            header('Location: ' . listUrl($view, $q, $searchField, ['saved' => 1]));
            exit;
        }

        if ($action === 'delete') {
            $original = decodeRowKey((string)($_POST['original'] ?? ''));
            foreach ($primaryKeys as $pk) {
                if (!array_key_exists($pk, $original)) throw new RuntimeException('缺少刪除資料的主鍵：' . $pk);
            }
            $where = [];
            $params = [];
            foreach ($primaryKeys as $pk) {
                $where[] = qi($pk) . ' <=> ?';
                $params[] = $original[$pk];
            }
            $stmtDelete = $MYSQL->prepare(
                'DELETE FROM ' . qi(rankUiTable($table)) . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
            );
            $stmtDelete->execute($params);
            if ($table === 'TOURNAMENT') {
                saveTournamentInfo($MYSQL, $infoChange);
                $MYSQL->commit();
            }
            header('Location: ' . listUrl($view, $q, $searchField, ['deleted' => 1]));
            exit;
        }

        if ($editToken !== '') {
            $original = decodeRowKey($editToken);
            foreach ($primaryKeys as $pk) {
                if (!array_key_exists($pk, $original)) throw new RuntimeException('修改資料的主鍵格式不正確。');
            }
            $where = [];
            $params = [];
            foreach ($primaryKeys as $pk) {
                $where[] = qi($pk) . ' <=> ?';
                $params[] = $original[$pk];
            }
            $stmtEdit = $MYSQL->prepare(
                'SELECT * FROM ' . qi(rankReadTable($table)) . ' WHERE ' . implode(' AND ', $where) . ' LIMIT 1'
            );
            $stmtEdit->execute($params);
            $editRow = $stmtEdit->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$editRow) throw new RuntimeException('找不到要修改的資料。');
        }

        if ($serverPaged) {
            $serverFilters = rankPagedFilters($_GET['f'] ?? '', $columns);
            // Column index from the visible table, excluding the drag-only hidden sort_order.
            $visibleColumns = in_array($table, ['SITE_RESOURCE','SITE_RULE_ITEM'], true)
                ? array_values(array_filter($columns, static fn(string $column): bool => $column !== 'sort_order'))
                : $columns;
            $serverSort = filter_var($_GET['sort'] ?? -1, FILTER_VALIDATE_INT);
            if ($serverSort === false || $serverSort < 0 || $serverSort >= count($visibleColumns)) $serverSort = -1;
            $querySort = $serverSort < 0 ? -1 : array_search($visibleColumns[$serverSort], $columns, true);
            $serverDir = (string)($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
            $requestedPage = filter_var($_GET['p'] ?? 1, FILTER_VALIDATE_INT);
            $requestedPage = $requestedPage === false ? 1 : max(1, $requestedPage);
            // Preserve the original manual/category ordering unless a header sort is selected.
            $defaultOrder = match ($table) {
                'GAME' => '`比賽` DESC, `輪次` DESC, `P1` DESC, `P2` DESC',
                'SITE_RESOURCE' => "FIELD(category, 'learning', 'playing'), sort_order, id",
                'SITE_RULE_ITEM' => "FIELD(page_slug, 'rulehome', 'renju-rule', 'gomoku-rule', 'other'), sort_order, id",
                'SITE_NOTICE' => "`is_pinned` DESC, `notice_date` DESC, `sort_order` DESC, `id` DESC",
                default => '',
            };
            [$rows, $serverTotal, $serverPage, $serverLimit] = rankPagedQuery(
                $MYSQL, $table, $columns, $columnMeta, $primaryKeys,
                $q, $searchField, $serverFilters, $requestedPage, $querySort, $serverDir,
                $defaultOrder
            );
        } else {
            $sql = 'SELECT * FROM ' . qi(rankReadTable($table));
            $params = [];
            if ($q !== '' && $columns) {
                if ($searchField !== '') {
                    $sql .= ' WHERE CAST(' . qi($searchField) . ' AS CHAR) LIKE ?';
                    $params[] = '%' . $q . '%';
                } else {
                    $parts = [];
                    foreach ($columns as $column) {
                        $parts[] = 'CAST(' . qi($column) . ' AS CHAR) LIKE ?';
                        $params[] = '%' . $q . '%';
                    }
                    $sql .= ' WHERE ' . implode(' OR ', $parts);
                }
            }
            if ($table === 'SITE_RESOURCE') {
                $sql .= " ORDER BY FIELD(category, 'learning', 'playing'), sort_order, id";
            } elseif ($table === 'SITE_RULE_ITEM') {
                $sql .= " ORDER BY FIELD(page_slug,'rulehome','renju-rule','gomoku-rule','other'),sort_order,id";
            } elseif ($table === 'SITE_NOTICE') {
                $sql .= ' ORDER BY `is_pinned` DESC, `notice_date` DESC, `sort_order` DESC, `id` DESC';
            } else {
                $sql .= ' ORDER BY 1 DESC';
            }
            $stmt = $MYSQL->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        http_response_code(404);
        $error = '找不到指定的功能頁。';
    }
} catch (Throwable $e) {
    if (isset($MYSQL) && $MYSQL->inTransaction()) $MYSQL->rollBack();
    $error = $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="zh-Hant">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>台灣連珠排名管理</title>
<link rel="stylesheet" href="../renju.css?v=20261109buttons1">
<link rel="stylesheet" href="admin.css?v=20261109buttons1">
<?php if ($view === 'site-rules'): ?><link rel="stylesheet" href="rule-tree-admin.css?v=20261024v">
<?php if ($view === 'site-rules'): ?><link rel="stylesheet" href="../rule-tree-visual.css?v=20261109theme1"><?php endif; ?>
<?php if ($view === 'site-rules'): ?><link rel="stylesheet" href="../rule-tree-content.css?v=20261024k"><?php endif; ?><?php endif; ?>
<link rel="stylesheet" href="pagination.css?v=20261023d">
<link rel="stylesheet" href="table-tools.css?v=20261024a">
</head>
<body>
<div class="app">
<?php $rankTopbarActive = $view === 'rating-tools' ? 'ranking' : $view; require __DIR__ . '/topbar.php'; ?>

<main class="main">

<?php if ($view === 'ranking' || $view === 'rating-tools'): ?>
    <section class="panel tools-panel">
        <nav class="tool-tabs" aria-label="排名與等級分">
            <a class="tool-tab <?= $view === 'ranking' ? 'active' : '' ?>" href="./?view=ranking">正式排名</a>
            <?php foreach ($ratingTools as $key => $meta): ?>
                <a class="tool-tab <?= $view === 'rating-tools' && $tool === $key ? 'active' : '' ?>" href="<?= h(listUrl('rating-tools', '', '', ['tool' => $key])) ?>"><?= h($meta['title']) ?></a>
            <?php endforeach; ?>
            <a class="tool-tab export" href="../riftw/rank.php" target="_blank" rel="noopener">查看前台排名 ↗</a>
        </nav>
        <?php
        $source = $MYSQL->query('SELECT database_date,imported_at FROM RENJUNET_IMPORT ORDER BY imported_at DESC,id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $batch = $MYSQL->query('SELECT id,finished_at FROM RENJUNET_ELO_RUN WHERE id=(SELECT MAX(run_id) FROM RENJUNET_ELO)')->fetch(PDO::FETCH_ASSOC);
        $official = $MYSQL->query('SELECT COUNT(*) AS n, MAX(比賽) AS last_tour FROM UI_RANK')->fetch(PDO::FETCH_ASSOC);
        ?>
        <div class="tool-description" style="flex-wrap:wrap">
            <strong>正式排名 <?= number_format($official['n']) ?> 筆 · 最後賽號 <?= (int)$official['last_tour'] ?></strong>
            <span>世界資料 <?= h($source['database_date'] ?? '未匯入') ?></span>
            <span>使用中 Elo <?= $batch ? '#' . (int)$batch['id'] . ' · ' . h($batch['finished_at']) : '尚無批次' ?></span>
            <?php if ($source && $batch && $source['imported_at'] > $batch['finished_at']): ?>
                <strong style="color:#92400e">世界資料已更新，台灣試算仍使用第 <?= (int)$batch['id'] ?> 批 Elo。</strong>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>
<?php if ($view === 'rating-tools'): ?>
    <section class="panel tools-panel">
        <?php require __DIR__ . '/' . $ratingTools[$tool]['file']; ?>
    </section>

<?php elseif ($view === 'site-rules'): ?>
    <?php require __DIR__ . '/rule-tree-panel.php'; ?>
<?php elseif ($current): ?>
    <section class="panel">
        <div class="panel-head">
            <h2><?= h($current['title']) ?></h2>
            <div class="panel-tools">
                <a class="btn primary" data-rank-create-trigger href="<?= h(listUrl($view, $q, $searchField, ['new' => 1])) ?>">＋ 新增</a>
                <?php if ($view === 'games'): ?><a class="btn" href="renjunet-game-import.php">從 RenjuNet 匯入棋譜</a><?php endif; ?>
                <?php if ($view === 'tournaments'): ?>
                <a class="btn" href="events.php">賽事管理</a>
                <a class="btn" href="tournament-result.php">歷史戰績 HTML</a>
                <span>新增組別前請先建立賽事。比賽資訊由同一賽事共用，留空沿用歷史戰績。</span>
                <a class="btn" href="sched-import.php">從 Sched 匯入比賽</a>
                <a class="btn" href="player-transfer.php">轉移棋士</a>
                <details class="shift-tool">
                    <summary class="btn">空出賽號</summary>
                    <div class="shift-popover">
                        <strong>在指定賽號後空出一號</strong>
                        <p>例如輸入 179，從 180 起的賽號會全部加 1。對局、排名、段級、名人、歷程及首頁公告的關聯賽號會同步更新。外部舊網址不會轉址。</p>
                        <form class="shift-form" method="post" onsubmit="return confirm('確定要空出下一個賽號並同步更新所有關聯賽號嗎？')">
                            <input type="hidden" name="action" value="shift_tournament_number"><input type="hidden" name="view" value="tournaments">
                            <input type="hidden" name="csrf" value="<?= h($_SESSION['rank_rebuild_csrf']) ?>">
                            <input type="number" name="after_tour" min="1" step="1" required placeholder="指定賽號"><button class="btn danger" type="submit">確認空出</button>
                        </form>
                    </div>
                </details>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($editRow && $columns): ?>
        <form class="edit-panel" method="post">
            <h3>修改 <?= h($current['title']) ?>資料</h3>
            <input type="hidden" name="action" value="update"><input type="hidden" name="csrf" value="<?= h($_SESSION['rank_rebuild_csrf']) ?>"><input type="hidden" name="view" value="<?= h($view) ?>"><input type="hidden" name="q" value="<?= h($q) ?>"><input type="hidden" name="field_search" value="<?= h($searchField) ?>"><?= $serverPaged ? '<input type="hidden" name="f" value="' . h((string)($_GET['f'] ?? '')) . '"><input type="hidden" name="sort" value="' . h((string)($_GET['sort'] ?? '')) . '"><input type="hidden" name="dir" value="' . h((string)($_GET['dir'] ?? '')) . '"><input type="hidden" name="p" value="' . $serverPage . '">' : '' ?><input type="hidden" name="original" value="<?= h(encodeRowKey($editRow, $primaryKeys)) ?>">
            <div class="edit-grid">
            <?php foreach ($columns as $column):
                if (in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'sort_order') continue;
                $meta = $columnMeta[$column] ?? [];
                $type = inputTypeForColumn((string)($meta['Type'] ?? ''));
                $step = $type === 'number' ? ' step="any"' : '';
                $value = $editRow[$column] ?? '';
                $isSiteNoticeId = in_array($current['table'], ['SITE_NOTICE','SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'id';
                $fieldOptions = siteContentFieldOptions($current['table'], $column);
                if ($type === 'datetime-local' && $value) $value = str_replace(' ', 'T', substr((string)$value, 0, 16));
            ?>
                <div class="edit-field"><label><?= h(adminColumnLabel($current['table'], $column)) ?><?= in_array($column, $primaryKeys, true) ? '（主鍵）' : '' ?></label>
                <?php if (rankDerivedField($current['table'], $column)): ?>
                        <input readonly value="<?= h(adminCellValue($current['table'], $column, $value)) ?>">
                    <?php elseif ($fieldOptions !== null): ?>
                    <select name="field[<?= h($column) ?>]">
                    <?php foreach ($fieldOptions as $optionValue => $optionLabel): ?>
                        <option value="<?= h($optionValue) ?>" <?= (string)$value === (string)$optionValue ? 'selected' : '' ?>><?= h($optionLabel) ?></option>
                    <?php endforeach; ?>
                    </select>
                <?php elseif (in_array($column, ['description_html','content_text','比賽資訊'], true)): ?>
                    <textarea class="<?= $column === 'content_text' ? 'rule-text-input' : '' ?>" rows="<?= $column === 'content_text' ? 7 : 3 ?>" name="field[<?= h($column) ?>]"><?= h($value) ?></textarea>
                <?php else: ?>
                    <input type="<?= h($type) ?>"<?= $step ?> name="field[<?= h($column) ?>]" value="<?= h($value) ?>"<?= $isSiteNoticeId ? ' readonly' : '' ?>>
                <?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <div class="edit-actions"><button class="btn primary" type="submit" >儲存修改</button><a class="btn" href="<?= h(listUrl($view, $q, $searchField)) ?>">取消</a></div>
        </form>
        <?php endif; ?>

        <?php if ($serverPaged): ?><?= rankPagedPager($view, $serverPage, $serverTotal, $serverLimit) ?><?php endif; ?>
        <?php if (($rows || $serverPaged) && $columns): ?>
        <?php if ($isNew && $columns): ?>
        <form id="rank-inline-create-form" method="post" action="<?= h(listUrl($view, $q, $searchField, ['new' => 1])) ?>">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['rank_rebuild_csrf']) ?>">
            <input type="hidden" name="view" value="<?= h($view) ?>">
            <input type="hidden" name="q" value="<?= h($q) ?>">
            <input type="hidden" name="field_search" value="<?= h($searchField) ?>">
            <?php foreach (['f','sort','dir','p'] as $contextKey): ?>
            <?php if (isset($_GET[$contextKey]) && is_string($_GET[$contextKey])): ?>
            <input type="hidden" name="<?= h($contextKey) ?>" value="<?= h($_GET[$contextKey]) ?>">
            <?php endif; ?>
            <?php endforeach; ?>
        </form>
        <?php endif; ?>
        <div class="table-wrap"><table class="data<?= in_array($view, ['site-resources','site-rules'], true) ? ' resource-draggable' : '' ?><?= $view === 'site-rules' ? ' rule-item-table' : '' ?>"<?= in_array($view, ['site-resources','site-rules'], true) ? ' data-resource-csrf="' . h((string)$_SESSION['rank_rebuild_csrf']) . '" data-reorder-view="' . h($view) . '" data-site-csrf="' . h((string)$_SESSION['rank_rebuild_csrf']) . '"' : '' ?><?= $view === 'tournaments' ? ' data-site-csrf="' . h($_SESSION['rank_rebuild_csrf']) . '"' : '' ?><?= $serverPaged ? ' data-server-paged="1" data-initial-sort="' . (int)$serverSort . '" data-sort-dir="' . h($serverDir) . '" data-filters="' . h(json_encode($serverFilters, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) . '"' : '' ?>><thead><tr>
        <?php foreach ($columns as $column):
            if (in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'sort_order') continue;
            $inlineOptions = siteContentFieldOptions($current['table'], $column);
            $inlineType = ($column === '比賽資訊' || ($current['table'] === 'SITE_RULE_ITEM' && $column === 'content_text')) ? 'textarea' : ($current['table'] === 'SITE_NOTICE' ? inputTypeForColumn((string)($columnMeta[$column]['Type'] ?? '')) : 'text');
        ?>
            <th data-column="<?= h($column) ?>" data-input-type="<?= h($inlineType) ?>"<?= in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'id' ? ' data-no-sort="1"' : '' ?>
                <?php if ($inlineOptions !== null): ?>data-options="<?= h(json_encode($inlineOptions, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) ?>"<?php endif; ?>
                <?php if (rankDerivedField($current['table'], $column) || (in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'id') || ($current['table'] === 'SITE_NOTICE' && $column === 'id')): ?>data-readonly="1"<?php endif; ?>><?= in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'id' ? '排序' : h(adminColumnLabel($current['table'], $column)) ?></th>
        <?php endforeach; ?><th>操作</th></tr></thead><tbody>
        <?php if ($isNew && $columns): ?>
        <tr class="rank-inline-create-row" data-rank-create-row>
            <?php foreach ($columns as $column):
                if (in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'sort_order') continue;
                $meta = $columnMeta[$column] ?? [];
                $type = inputTypeForColumn((string)($meta['Type'] ?? ''));
                $default = $column === '序號' && in_array($current['table'], ['DEN','SUMMARY'], true) ? '' :
                    ($newDefaults[$column] ?? ($meta['Default'] ?? ''));
                if ($default === null) $default = '';
                $autoId = in_array($current['table'], ['SITE_NOTICE','SITE_RESOURCE','SITE_RULE_ITEM'], true) &&
                    $column === 'id' && str_contains((string)($meta['Extra'] ?? ''), 'auto_increment');
                $autoChronological = $column === '序號' && in_array($current['table'], ['DEN','SUMMARY'], true);
                $fieldOptions = siteContentFieldOptions($current['table'], $column);
            ?>
            <td<?= $column === 'content_text' ? ' class="rule-content-cell"' : '' ?>>
                <?php if ($autoId || rankDerivedField($current['table'], $column)): ?>
                    <span class="rank-inline-auto">自動產生</span>
                <?php elseif ($autoChronological): ?>
                    <input type="text" value="依日期自動" readonly aria-label="<?= h(adminColumnLabel($current['table'], $column)) ?>">
                <?php elseif ($fieldOptions !== null): ?>
                    <select form="rank-inline-create-form" name="field[<?= h($column) ?>]" aria-label="<?= h(adminColumnLabel($current['table'], $column)) ?>">
                    <?php foreach ($fieldOptions as $optionValue => $optionLabel): ?>
                        <option value="<?= h($optionValue) ?>"<?= (string)$default === (string)$optionValue ? ' selected' : '' ?>><?= h($optionLabel) ?></option>
                    <?php endforeach; ?>
                    </select>
                <?php elseif (in_array($column, ['description_html','content_text','比賽資訊'], true)): ?>
                    <textarea form="rank-inline-create-form" name="field[<?= h($column) ?>]" rows="<?= $column === 'content_text' ? 5 : 3 ?>" aria-label="<?= h(adminColumnLabel($current['table'], $column)) ?>"><?= h($default) ?></textarea>
                <?php else: ?>
                    <input form="rank-inline-create-form" type="<?= h($type) ?>"<?= $type === 'number' ? ' step="any"' : '' ?> name="field[<?= h($column) ?>]" value="<?= h($default) ?>" aria-label="<?= h(adminColumnLabel($current['table'], $column)) ?>">
                <?php endif; ?>
            </td>
            <?php endforeach; ?>
            <td class="actions-cell rank-inline-create-actions">
                <button class="btn primary" form="rank-inline-create-form" type="submit">儲存</button>
                <a class="btn" data-rank-create-cancel href="<?= h(listUrl($view, $q, $searchField, ['new' => null])) ?>">取消</a>
            </td>
        </tr>
        <?php endif; ?>
        <?php foreach ($rows as $row): $rowKey = encodeRowKey($row, $primaryKeys); ?>
            <tr<?= in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) ? ' data-resource-id="' . (int)$row['id'] . '" data-resource-category="' . h((string)($row[$current['table'] === 'SITE_RESOURCE' ? 'category' : 'page_slug'] ?? '')) . '"' : '' ?>>
                <?php foreach ($columns as $column):
                    if (in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'sort_order') continue;
                    if (in_array($current['table'], ['SITE_RESOURCE','SITE_RULE_ITEM'], true) && $column === 'id'): ?>
                    <td data-raw-value="<?= (int)$row['id'] ?>" class="resource-drag-cell">
                        <button class="resource-drag-handle" type="button" aria-label="拖曳以調整排序" title="拖曳調整排序">
                            <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 7h12M6 12h12M6 17h12"/></svg>
                        </button>
                    </td>
                    <?php else: ?>
                    <td<?= $current['table'] === 'SITE_RULE_ITEM' && $column === 'content_text' ? ' class="rule-content-cell"' : '' ?> data-raw-value="<?= h($column === '對局類型' ? adminCellValue('GAME', $column, $row[$column]) : ($row[$column] ?? '')) ?>"><?= h(adminCellValue($current['table'], $column, $row[$column] ?? '')) ?></td>
                    <?php endif; ?>
                <?php endforeach; ?><td class="actions-cell">
                <a class="action-link icon-action" href="<?= h(listUrl($view, $q, $searchField, ['edit' => $rowKey])) ?>" title="修改" aria-label="修改"><?= rankActionIcon('edit') ?></a>
                <form class="delete-form" method="post" onsubmit="return confirm('確定要刪除這筆資料嗎？此動作無法復原。')"><input type="hidden" name="action" value="delete"><input type="hidden" name="csrf" value="<?= h($_SESSION['rank_rebuild_csrf']) ?>"><input type="hidden" name="view" value="<?= h($view) ?>"><input type="hidden" name="q" value="<?= h($q) ?>"><input type="hidden" name="field_search" value="<?= h($searchField) ?>"><?= $serverPaged ? '<input type="hidden" name="f" value="' . h((string)($_GET['f'] ?? '')) . '"><input type="hidden" name="sort" value="' . h((string)($_GET['sort'] ?? '')) . '"><input type="hidden" name="dir" value="' . h((string)($_GET['dir'] ?? '')) . '"><input type="hidden" name="p" value="' . $serverPage . '">' : '' ?><input type="hidden" name="original" value="<?= h($rowKey) ?>"><button class="delete-link icon-action icon-action--danger" type="submit" title="刪除" aria-label="刪除"><?= rankActionIcon('delete') ?></button></form>
                <?php if ($current['table'] === 'PLAYER' && isset($row['代號'])): ?><a class="action-link" href="player.php?PLAYER=<?= rawurlencode((string)$row['代號']) ?>">棋士頁</a><?php endif; ?>
                <?php if ($current['table'] === 'SUMMARY' && isset($row['代號'])): ?><a class="action-link" href="../riftw/player.php?PLAYER=<?= rawurlencode((string)$row['代號']) ?>">棋士頁</a><?php endif; ?>
                <?php if ($current['table'] === 'TOURNAMENT' && isset($row['賽號'])): ?><a class="action-link" href="swiss.php?TOUR=<?= rawurlencode((string)$row['賽號']) ?>">戰績</a><?php endif; ?>
            </td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
        <?php if ($serverPaged && !$rows): ?><div class="empty">沒有符合條件的資料，可雙擊欄標題調整或清除篩選。</div><?php endif; ?>
        <?php else: ?><div class="empty"><?= $q !== '' ? '搜尋不到符合的資料。' : '目前沒有資料。' ?></div><?php endif; ?>
        <?php if ($serverPaged): ?><?= rankPagedPager($view, $serverPage, $serverTotal, $serverLimit) ?><?php endif; ?>
    </section>
<?php endif; ?>
</main>
<?php if ($error !== '' || $message !== ''): ?>
<div class="rank-toast <?= $error !== '' ? 'rank-toast--error' : 'rank-toast--success' ?>"
    data-rank-toast<?= $error === '' ? ' data-auto-dismiss="3800"' : '' ?>
    role="<?= $error !== '' ? 'alert' : 'status' ?>">
    <span class="rank-toast-symbol" aria-hidden="true">
        <?php if ($error !== ''): ?>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v6M12 17h.01"/></svg>
        <?php else: ?>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/></svg>
        <?php endif; ?>
    </span>
    <span class="rank-toast-message"><?= $error !== '' ? '操作失敗：' . h($error) : h($message) ?></span>
    <button type="button" class="rank-toast-close" data-rank-toast-close aria-label="關閉提示" title="關閉">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M18 6 6 18M6 6l12 12"/></svg>
    </button>
</div>
<?php endif; ?>
</div>
<script src="rank-toast.js?v=20261024s"></script>
<script src="table-tools.js?v=20261023e"></script>
<script src="inline-create.js?v=20261023b"></script>
<script src="bottom-scroll.js?v=20261024a"></script>
<script src="pagination.js?v=20261023d"></script>
<?php if ($view === 'site-rules'): ?><script src="../rule-tree-connectors.js?v=20261024e"></script><script src="../rule-tree-content.js?v=20261024d"></script><script src="rule-tree-admin.js?v=20261024h"></script><?php endif; ?>
</body>
</html>