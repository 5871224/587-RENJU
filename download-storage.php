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
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['id'=>$id, 'received'=>$next, 'url'=>$next === $size ? '/download-file.php?id='.$id : null];
}
