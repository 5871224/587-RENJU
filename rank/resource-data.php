<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/site-content-lib.php';

const RESOURCE_SITES = ['learning'=>'學習網站', 'playing'=>'下棋網站'];

function resourceSites(PDO $db, bool $lock = false): array
{
    $sql = "SELECT id,category,title,url,language,description_html,sort_order,is_visible
            FROM SITE_RESOURCE ORDER BY FIELD(category,'learning','playing'),sort_order,id";
    $sites = [];
    foreach ($db->query($sql.($lock ? ' FOR UPDATE' : ''))->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sites[(int)$r['id']] = [
            'id'=>(int)$r['id'], 'category'=>$r['category'], 'name'=>$r['title'], 'url'=>$r['url'],
            'version'=>$r['language'], 'summary'=>$r['description_html'],
            'position'=>(int)$r['sort_order'], 'visible'=>(bool)$r['is_visible']
        ];
    }
    return $sites;
}

function siteStamp(array $sites): string
{
    return hash('sha256',json_encode($sites,JSON_THROW_ON_ERROR));
}

function resourceDocument(PDO $db): array
{
    siteContentEnsureTables($db);
    $doc = loadDownloadPage($db);
    $sites = resourceSites($db);
    $doc['sitesStamp'] = siteStamp($sites);
    $slots = $doc['page']['siteSlots'] ?? ['learning'=>0,'playing'=>1];
    asort($slots);
    unset($doc['page']['siteSlots']);
    foreach ($slots as $key=>$slot) {
        $title = RESOURCE_SITES[$key];
        $category = ['site'=>$key,'title'=>$title,'items'=>array_values(array_filter($sites,
            static fn($item)=>$item['category']===$key))];
        array_splice($doc['page']['groups'],$slot,0,[$category]);
    }
    return $doc;
}

function saveResources(PDO $db, array $input): array
{
    $page = $input['page'];
    if (!is_array($page['groups'] ?? null)) throw new InvalidArgumentException('缺少分類。');
    $siteGroups = [];
    $page['siteSlots'] = [];
    foreach ($page['groups'] as $i=>$group) {
        if (!isset($group['site'])) continue;
        $siteGroups[] = $group;
        $page['siteSlots'][$group['site']] = $i;
        unset($page['groups'][$i]);
    }
    $page['groups'] = array_values($page['groups']);
    if (count($siteGroups)!==count(RESOURCE_SITES) || array_diff_key(RESOURCE_SITES,$page['siteSlots'])) {
        throw new InvalidArgumentException('請重新整理線上資源後再儲存。');
    }
    $content = json_encode(downloadPage($page),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $db->beginTransaction();
    try {
        $old = resourceSites($db,true);
        if (($input['sitesStamp'] ?? '') !== siteStamp($old)) throw new RuntimeException('stale',409);
        $save = $db->prepare('UPDATE SITE_DOWNLOAD_PAGE SET content=?,revision=revision+1 WHERE id=1 AND revision=?');
        $save->execute([$content,$input['revision']]);
        if (!$save->rowCount()) throw new RuntimeException('stale',409);
        $update = $db->prepare('UPDATE SITE_RESOURCE SET category=?,title=?,url=?,language=?,description_html=?,sort_order=?,is_visible=? WHERE id=?');
        $insert = $db->prepare('INSERT INTO SITE_RESOURCE (category,title,url,language,description_html,sort_order,is_visible) VALUES(?,?,?,?,?,?,?)');
        foreach ($siteGroups as $group) {
            foreach ($group['items'] as $offset=>$item) {
                $item['position'] = $offset+1;
                $id = (int)($item['id'] ?? 0);
                if ($id && !isset($old[$id])) throw new InvalidArgumentException('網站項目重複或不存在。');
                $before = $old[$id] ?? null;
                unset($old[$id]);
                $item['category'] = $group['site'];
                if ($before && array_replace($before,['position'=>$item['position']]) === $item) {
                    if ($before['position'] !== $item['position']) {
                        $db->prepare('UPDATE SITE_RESOURCE SET sort_order=? WHERE id=?')->execute([$item['position'],$id]);
                    }
                    continue;
                }
                $url = trim($item['url']);
                $title = trim($item['name']);
                if ($title === '' || ($url !== ($before['url'] ?? null) && !siteContentSafeUrl($url,false))) {
                    throw new InvalidArgumentException('請填寫網站名稱及完整的 HTTP 或 HTTPS 網址。');
                }
                $html = $item['summary'] ?? '';
                if ($html !== ($before['summary'] ?? null)) $html = siteContentSanitizeHtml($html);
                $values = [$group['site'],$title,$url,$item['version'] ?? '',$html,(int)$item['position'],(int)($item['visible'] ?? true)];
                if ($id) $update->execute([...$values,$id]);
                else $insert->execute($values);
            }
        }
        if ($old) {
            if (count($old)!==1 || array_key_first($old)!==($input['deleteSite'] ?? null)) {
                throw new InvalidArgumentException('網站資料不完整，已取消儲存。');
            }
            $db->prepare('DELETE FROM SITE_RESOURCE WHERE id=?')->execute([array_key_first($old)]);
        }
        $stamp = siteStamp(resourceSites($db));
        $db->commit();
        return ['revision'=>$input['revision']+1,'sitesStamp'=>$stamp];
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        if ($error->getCode() === 409) throw new InvalidArgumentException('資料已更新，請重新整理後再試。');
        throw $error;
    }
}
