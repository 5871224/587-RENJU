<?php
declare(strict_types=1);

const DOWNLOAD_LIMIT = 100 * 1024 * 1024;
const DOWNLOAD_TYPES = ['zip','rar','7z','gz','tar','apk','exe','msi','dmg','lib','5db','db','sgf','ren','rnj','pos','txt','csv','json','pdf','doc','docx','xls','xlsx','xlsm','ppt','pptx','png','jpg','jpeg','webp'];

function downloadIniBytes(string $key): int
{
    $value = trim((string)ini_get($key));
    if (!preg_match('/^(\d+)\s*([KMG]?)$/i', $value, $match)) return 0;
    $power = strpos(' KMG', strtoupper($match[2] ?: ' '));
    return (int)min(PHP_INT_MAX, (float)$match[1] * (1024 ** $power));
}

function downloadUploadLimit(): int
{
    $limit = DOWNLOAD_LIMIT;
    if (($fileLimit = downloadIniBytes('upload_max_filesize')) > 0) $limit = min($limit, $fileLimit);
    // Reserve space for multipart framing and the (short) encoded filename.
    if (($bodyLimit = downloadIniBytes('post_max_size')) > 0) $limit = min($limit, max(0, $bodyLimit - 8192));
    return $limit;
}

class DownloadUploadTooLarge extends InvalidArgumentException {}

function downloadFileName(string $name): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($name === '' || strlen($name)>255 || !preg_match('//u',$name)
        || preg_match('~[\x00-\x1f\x7f/\\\\]~',$name) || !in_array($ext, DOWNLOAD_TYPES, true)) {
        throw new InvalidArgumentException('檔名過長或格式不支援。支援的格式可直接上傳，不用壓縮。');
    }
    $stem = trim(preg_replace('/[^\pL\pN _().-]+/u','_',pathinfo($name,PATHINFO_FILENAME)),'. ');
    // Keep executable-looking intermediate extensions out of public download names.
    $stem = preg_replace('/\.(?:php\d*|phtml|phar|cgi|pl|shtml|htaccess)(?=\.|$)/i','_',$stem);
    if (strlen($stem)>210) {
        $stem = substr($stem,0,210);
        while (!preg_match('//u',$stem)) $stem = substr($stem,0,-1);
    }
    return ($stem ?: 'download').'.'.$ext;
}

/** Accept one complete HTTP upload. No application chunks or database staging. */
function uploadDownloadFile(array $file, int $requestBytes): array
{
    $error = $file['error'] ?? null;
    $bodyLimit = downloadIniBytes('post_max_size');
    if (($bodyLimit>0 && $requestBytes>$bodyLimit) || in_array($error,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)) {
        throw new DownloadUploadTooLarge('檔案超過主機的單次上傳上限。');
    }
    if ($error!==UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new InvalidArgumentException('未收到完整檔案，請重新整理頁面後再上傳。');
    }
    $size = $file['size'] ?? 0;
    if (!is_int($size) || $size<1) throw new InvalidArgumentException('請選擇非空白檔案。');
    if ($size>downloadUploadLimit()) throw new DownloadUploadTooLarge('檔案超過單次上傳上限。');
    $name = downloadFileName(trim((string)($file['name'] ?? '')));
    $dir = __DIR__.'/program/0/';
    if (!is_file($dir.'.htaccess') || !is_writable($dir)) {
        throw new InvalidArgumentException('下載資料夾無法寫入，請檢查網站程式權限。');
    }
    $id = bin2hex(random_bytes(16));
    // The staging suffix is not publicly served; only a verified full file gets the final name.
    $staged = $dir.'.'.$id.'.part';
    if (!@move_uploaded_file($file['tmp_name'],$staged)) {
        throw new InvalidArgumentException('下載資料夾寫入失敗，請檢查權限或容量。');
    }
    try {
        if (filesize($staged)!==$size || !@chmod($staged,0644)) {
            throw new InvalidArgumentException('無法完成檔案寫入，原有檔案未變更。');
        }
        $reservation = @fopen($dir.$name,'xb');
        if ($reservation===false && file_exists($dir.$name)) {
            $name = pathinfo($name,PATHINFO_FILENAME).'-'.substr($id,0,10).'.'.pathinfo($name,PATHINFO_EXTENSION);
            $reservation = @fopen($dir.$name,'xb');
        }
        if ($reservation===false) throw new InvalidArgumentException('下載資料夾無法建立檔名，原有檔案未覆寫。');
        fclose($reservation);
        if (!@rename($staged,$dir.$name)) {
            @unlink($dir.$name);
            throw new InvalidArgumentException('下載資料夾無法發布檔案。');
        }
        return ['received'=>$size,'url'=>'/program/0/'.rawurlencode($name),'filename'=>$name];
    } finally {
        if (is_file($staged)) @unlink($staged);
    }
}
