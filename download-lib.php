<?php
declare(strict_types=1);

function downloadPage(array $input, bool $public = false): array
{
    $read = static function (array $row, string $key, bool $required = false): string {
        $s = $row[$key] ?? '';
        if (!is_string($s) || ($required && trim($s) === '')) {
            throw new InvalidArgumentException('請填寫分類、名稱和下載網址。');
        }
        $s = trim($s);
        if ($s !== '' && in_array($key, ['url','extraUrl','noteUrl'], true)) {
            if (preg_match('~[\x00-\x20\x7f\\\\]~', $s) ||
                !(preg_match('~^/(?!/)~', $s) ||
                  (preg_match('~^https?://~i', $s) && filter_var($s, FILTER_VALIDATE_URL)))) {
                throw new InvalidArgumentException('網址須以 /、https:// 或 http:// 開頭，請檢查「'.($row['name'] ?? '').'」。');
            }
        }
        return $s;
    };
    $page = ['intro'=>$read($input,'intro'), 'footer'=>$read($input,'footer'), 'groups'=>[]];
    if (!is_array($input['groups'] ?? null)) throw new InvalidArgumentException('缺少分類資料。');
    foreach ($input['groups'] as $group) {
        if (!is_array($group['items'] ?? null) || !is_bool($group['visible'] ?? null) || !is_bool($group['grid'] ?? null)) {
            throw new InvalidArgumentException('分類格式錯誤。');
        }
        if ($public && !$group['visible']) continue;
        $g = ['title'=>$read($group,'title',true), 'intro'=>$read($group,'intro'),
              'visible'=>$group['visible'], 'grid'=>$group['grid'], 'items'=>[]];
        foreach ($group['items'] as $row) {
            if (!is_bool($row['visible'] ?? null)) throw new InvalidArgumentException('項目格式錯誤。');
            if ($public && !$row['visible']) continue;
            $item = ['visible'=>$row['visible']];
            foreach (['name','url','version','summary','extra','extraUrl','note','noteUrl'] as $key) {
                $item[$key] = $read($row, $key, $key === 'name' || $key === 'url');
            }
            if (($item['extra'] === '') !== ($item['extraUrl'] === '')) {
                throw new InvalidArgumentException('附加連結請同時填寫文字與網址。');
            }
            $g['items'][] = $item;
        }
        if (!$public || $g['items']) $page['groups'][] = $g;
    }
    return $page;
}

function loadDownloadPage(PDO $db, bool $public = false): array
{
    $sql = 'SELECT revision, content FROM SITE_DOWNLOAD_PAGE WHERE id=1';
    try {
        $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') throw $e;
        $db->exec('CREATE TABLE IF NOT EXISTS SITE_DOWNLOAD_PAGE (
            id TINYINT UNSIGNED PRIMARY KEY, revision INT UNSIGNED NOT NULL,
            content MEDIUMTEXT NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $row = false;
    }
    if (!$row) {
        $seed = require __DIR__.'/download-seed.php';
        $page = downloadPage(json_decode($seed,true,32,JSON_THROW_ON_ERROR));
        $db->prepare('INSERT INTO SITE_DOWNLOAD_PAGE (id,revision,content) VALUES (1,1,?)
            ON DUPLICATE KEY UPDATE id=id')->execute([json_encode($page,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $row = $db->query($sql)->fetch(PDO::FETCH_ASSOC);
    }
    return ['revision'=>(int)$row['revision'], 'page'=>downloadPage(json_decode($row['content'],true,32,JSON_THROW_ON_ERROR),$public)];
}
