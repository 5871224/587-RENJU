<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/site-content-lib.php';
require_once dirname(__DIR__).'/download-lib.php';

// One import, retaining the original site and download records as a backup.
function importResourcePage(PDO $db): void
{
    siteContentEnsureTables($db);
    $page = loadDownloadPage($db)['page'];
    foreach ($page['groups'] as $index=>&$group) {
        $group['key'] = $index === 0 ? 'programs' : 'programs-'.$index;
    }
    unset($group);
    $sites = ['learning'=>[], 'playing'=>[]];
    $rows = $db->query('SELECT category,title,url,language,description_html,is_visible FROM SITE_RESOURCE ORDER BY sort_order,id');
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $sites[$row['category']][] = [
            'name'=>$row['title'], 'url'=>$row['url'], 'version'=>$row['language'],
            'summary'=>$row['description_html'], 'html'=>true, 'visible'=>(bool)$row['is_visible']
        ];
    }
    $slots = $page['siteSlots'] ?? ['learning'=>0,'playing'=>1];
    asort($slots);
    foreach ($slots as $key=>$index) {
        $group = ['key'=>$key,'title'=>$key==='learning'?'學習網站':'下棋網站',
                  'items'=>$sites[$key], 'grid'=>false, 'intro'=>''];
        array_splice($page['groups'],$index,0,[$group]);
    }
    unset($page['siteSlots']);
    $content = json_encode(validateResourcePage($page),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $db->exec('CREATE TABLE IF NOT EXISTS SITE_RESOURCE_PAGE (
        id TINYINT UNSIGNED PRIMARY KEY, revision INT UNSIGNED NOT NULL,
        content MEDIUMTEXT NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->prepare('INSERT INTO SITE_RESOURCE_PAGE(id,revision,content) VALUES(1,1,?)
        ON DUPLICATE KEY UPDATE id=id')->execute([$content]);
}

function validateResourcePage(array $input): array
{
    $page = downloadPage($input);
    unset($page['siteSlots']);
    $keys = [];
    $titles = [];
    foreach ($page['groups'] as $i=>&$group) {
        $key = $input['groups'][$i]['key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-z0-9-]+$/D',$key) || isset($keys[$key])) {
            throw new InvalidArgumentException('分類識別碼錯誤，請重新整理。');
        }
        if (isset($titles[$group['title']])) throw new InvalidArgumentException('分類名稱已存在。');
        $titles[$group['title']] = true;
        $keys[$key] = true;
        $group['key'] = $key;
        foreach ($group['items'] as $j=>&$item) {
            $source = $input['groups'][$i]['items'][$j];
            $item['visible'] = ($source['visible'] ?? true) !== false;
            $item['html'] = ($source['html'] ?? false) === true;
            if ($item['html']) $item['summary'] = siteContentSanitizeHtml($item['summary']);
        }
        unset($item);
    }
    unset($group);
    return $page;
}

function resourceDocument(PDO $db): array
{
    $sql = 'SELECT revision,content FROM SITE_RESOURCE_PAGE WHERE id=1';
    try {
        $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        $row = false;
    }
    if (!$row) {
        importResourcePage($db);
        $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    }
    return ['revision'=>(int)$row['revision'],'page'=>json_decode($row['content'],true,32,JSON_THROW_ON_ERROR)];
}

function publicResourceGroups(PDO $db): array
{
    $result = [];
    foreach (resourceDocument($db)['page']['groups'] as $group) {
        $group['items'] = array_values(array_filter($group['items'],static fn($item)=>$item['visible']));
        if ($group['items']) $result[] = $group;
    }
    return $result;
}

function saveResources(PDO $db, array $input): array
{
    $page = validateResourcePage($input['page']);
    $content = json_encode($page,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $save = $db->prepare('UPDATE SITE_RESOURCE_PAGE SET content=?,revision=revision+1 WHERE id=1 AND revision=?');
    $save->execute([$content,$input['revision']]);
    if (!$save->rowCount()) throw new InvalidArgumentException('資料已更新，請重新整理後再試。');
    return ['revision'=>$input['revision']+1,'page'=>$page];
}

function removeEmptyResourceCategory(PDO $db, int $revision, string $key): array
{
    $doc = resourceDocument($db);
    if ($doc['revision'] !== $revision) throw new InvalidArgumentException('資料已更新，請重新整理後再試。');
    foreach ($doc['page']['groups'] as $i=>$group) {
        if ($group['key'] !== $key) continue;
        if ($group['items']) throw new InvalidArgumentException('分類仍有項目，無法刪除。');
        array_splice($doc['page']['groups'],$i,1);
        // The save uses the same revision as the check, so a concurrent move cannot be deleted.
        return saveResources($db,$doc);
    }
    throw new InvalidArgumentException('找不到指定分類。');
}
