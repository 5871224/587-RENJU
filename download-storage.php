<?php
declare(strict_types=1);

const DOWNLOAD_PART = 524288;
const DOWNLOAD_LIMIT = 100 * 1024 * 1024;
const DOWNLOAD_TYPES = ['zip','rar','7z','gz','tar','apk','exe','msi','dmg','lib','5db','db','sgf','ren','rnj','pos','txt','csv','json','pdf','doc','docx','xls','xlsx','xlsm','ppt','pptx','png','jpg','jpeg','webp'];

function ensureDownloadStorage(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS SITE_DOWNLOAD_FILE (
        id CHAR(32) CHARACTER SET ascii PRIMARY KEY,
        filename VARCHAR(255) NOT NULL,
        total_size INT UNSIGNED NOT NULL,
        received INT UNSIGNED NOT NULL DEFAULT 0,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->exec('CREATE TABLE IF NOT EXISTS SITE_DOWNLOAD_PART (
        file_id CHAR(32) CHARACTER SET ascii NOT NULL,
        byte_offset INT UNSIGNED NOT NULL,
        payload MEDIUMBLOB NOT NULL,
        PRIMARY KEY(file_id,byte_offset),
        FOREIGN KEY(file_id) REFERENCES SITE_DOWNLOAD_FILE(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
}

function uploadDownloadPart(PDO $db, array $data, array $file): array
{
    if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('未收到完整檔案，請重新選檔上傳。');
    }
    $offset = filter_var($data['offset'] ?? null, FILTER_VALIDATE_INT);
    $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
    $id = $data['id'] ?? '';
    if (!$size || $size < 1 || $size > DOWNLOAD_LIMIT || $offset === false || $offset < 0 ||
        $offset >= $size || $offset % DOWNLOAD_PART !== 0 ||
        $file['size'] !== min(DOWNLOAD_PART, $size - $offset)) {
        throw new InvalidArgumentException('檔案大小或分段錯誤，請重新上傳。');
    }
    if ($offset === 0) {
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '' || strlen($name) > 255 || preg_match('~[\x00-\x1f\x7f/\\\\]~', $name) ||
            !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), DOWNLOAD_TYPES, true)) {
            throw new InvalidArgumentException('檔名過長或格式不支援，請縮短檔名或壓縮成 ZIP。');
        }
        ensureDownloadStorage($db);
        $db->exec('DELETE FROM SITE_DOWNLOAD_FILE WHERE received < total_size AND updated_at < NOW() - INTERVAL 1 DAY LIMIT 10');
        $id = bin2hex(random_bytes(16));
    } elseif (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        throw new InvalidArgumentException('上傳識別碼錯誤。');
    }
    $bytes = file_get_contents($file['tmp_name']);
    if ($bytes === false || strlen($bytes) !== $file['size']) throw new RuntimeException('Incomplete read');
    $next = $offset + strlen($bytes);
    $url = null;
    $db->beginTransaction();
    try {
        if (!$offset) {
            $db->prepare('INSERT INTO SITE_DOWNLOAD_FILE(id,filename,total_size) VALUES (?,?,?)')->execute([$id,$name,$size]);
        }
        $update = $db->prepare('UPDATE SITE_DOWNLOAD_FILE SET received=? WHERE id=? AND received=? AND total_size=?');
        $update->execute([$next,$id,$offset,$size]);
        if ($update->rowCount() !== 1) throw new InvalidArgumentException('檔案分段順序錯誤，請重新上傳。');
        $db->prepare('INSERT INTO SITE_DOWNLOAD_PART(file_id,byte_offset,payload) VALUES (?,?,UNHEX(?))')
            ->execute([$id,$offset,bin2hex($bytes)]);
        if ($next === $size) {
            $url = publishDownload($db,$id,$size);
            $db->prepare('DELETE FROM SITE_DOWNLOAD_FILE WHERE id=?')->execute([$id]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['id'=>$id, 'received'=>$next,  'url'=>$url];
}

/** Publish complete uploads only. The directory serves attachments with no script handler. */
function publishDownload(PDO $db, string $id, int $size): string
{
    $dir = __DIR__.'/program/0/';
    if (!is_file($dir.'.htaccess') || !is_writable($dir)) {
        throw new InvalidArgumentException('下載目錄尚未開放寫入，請檢查主機權限。');
    }
    $lookup = $db->prepare('SELECT filename FROM SITE_DOWNLOAD_FILE WHERE id=?');
    $lookup->execute([$id]);
    $name = (string)$lookup->fetchColumn();
    $ext = strtolower(pathinfo($name,PATHINFO_EXTENSION));
    if (!in_array($ext,DOWNLOAD_TYPES,true)) throw new InvalidArgumentException('不支援此格式。');
    $stem = trim(preg_replace('/[^\pL\pN _().-]+/u','_',pathinfo($name,PATHINFO_FILENAME)),'. ');
    $stem = preg_replace('/\.(?:php\d*|phtml|phar|cgi|pl|shtml|htaccess)(?=\.|$)/i','_',$stem);
    $stem = mb_strcut($stem ?: 'download',0,210,'UTF-8');
    $filename = $stem.'.'.$ext;
    $tmp = $dir.'.'.$id.'.part';
    $out = fopen($tmp,'xb');
    if (!$out) throw new RuntimeException('Unable to create staging file');
    try {
        $part = $db->prepare('SELECT payload FROM SITE_DOWNLOAD_PART WHERE file_id=? AND byte_offset=?');
        for ($offset=0; $offset<$size; $offset+=DOWNLOAD_PART) {
            $part->execute([$id,$offset]);
            $chunk = $part->fetchColumn();
            if (!is_string($chunk) || strlen($chunk)!==min(DOWNLOAD_PART,$size-$offset)
                || fwrite($out,$chunk)!==strlen($chunk)) throw new RuntimeException('Incomplete download');
        }
        if (!fflush($out)) throw new RuntimeException('Unable to flush download');
        fclose($out);
        // Reserve a new name exclusively, then atomically replace only that empty reservation.
        if (file_exists($dir.$filename)) $filename = $stem.'-'.substr($id,0,10).'.'.$ext;
        $reservation = fopen($dir.$filename,'xb');
        if (!$reservation) throw new RuntimeException('Unable to reserve file name');
        fclose($reservation);
        if (!rename($tmp,$dir.$filename)) {
            unlink($dir.$filename);
            throw new RuntimeException('Unable to publish download');
        }
        return '/program/0/'.rawurlencode($filename);
    } finally {
        if (is_resource($out)) fclose($out);
        if (is_file($tmp)) unlink($tmp);
    }
}
