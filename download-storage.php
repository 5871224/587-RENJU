<?php
declare(strict_types=1);

const DOWNLOAD_PART = 262144;
const DOWNLOAD_LIMIT = 100 * 1024 * 1024;
const DOWNLOAD_TYPES = ['zip','rar','7z','gz','tar','apk','exe','msi','dmg','lib','5db','db','sgf','ren','rnj','pos','txt','csv','json','pdf','doc','docx','xls','xlsx','xlsm','ppt','pptx','png','jpg','jpeg','webp'];

function downloadStagingDir(): string
{
    // Local to this PHP host, outside the public document tree.
    $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).'/renju-upload-'.substr(hash('sha256', __DIR__),0,20);
    if ((!is_dir($dir) && !@mkdir($dir,0700) && !is_dir($dir)) || is_link($dir) || !is_writable($dir)) {
        throw new InvalidArgumentException('暫存目錄無法寫入，請檢查網站程式權限。');
    }
    return $dir.'/';
}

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

/** PHP sessions serialize requests belonging to the same admin browser. */
function uploadDownloadPart(array $data, array $file, array &$session): array
{
    $error = $file['error'] ?? null;
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new InvalidArgumentException('分段超過伺服器上傳上限。');
        }
        throw new InvalidArgumentException('未收到完整檔案分段，請重新選檔上傳。');
    }
    $offset = filter_var($data['offset'] ?? null, FILTER_VALIDATE_INT);
    $size = filter_var($data['size'] ?? null, FILTER_VALIDATE_INT);
    $id = $data['id'] ?? '';
    if (!$size || $size<1 || $size>DOWNLOAD_LIMIT || $offset===false || $offset<0 || $offset>=$size
        || $offset%DOWNLOAD_PART!==0 || $file['size']!==min(DOWNLOAD_PART,$size-$offset)) {
        throw new InvalidArgumentException('檔案大小或分段錯誤，請重新上傳。');
    }
    $dir = __DIR__.'/program/0/';
    if (!is_file($dir.'.htaccess') || !is_writable($dir)) {
        throw new InvalidArgumentException('下載資料夾無法寫入，請檢查網站程式權限。');
    }
    $stage = downloadStagingDir();
    if ($offset===0) {
        $fileName = downloadFileName(trim((string)($data['name'] ?? '')));
        $previous = $session['download_upload']['id'] ?? '';
        if (preg_match('/^[a-f0-9]{32}$/D',$previous)) @unlink($stage.$previous.'.part');
        foreach (new DirectoryIterator($stage) as $entry) {
            if (!$entry->isLink() && preg_match('/^[a-f0-9]{32}\.part$/D',$entry->getFilename())
                && $entry->getMTime()<time()-86400) @unlink($entry->getPathname());
        }
        $id = bin2hex(random_bytes(16));
        $session['download_upload'] = ['id'=>$id,'filename'=>$fileName,'size'=>$size,'received'=>0];
    }
    $upload = $session['download_upload'] ?? [];
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D',$id)
        || ($upload['id'] ?? null)!==$id || ($upload['size'] ?? null)!==$size
        || ($upload['received'] ?? null)!==$offset) {
        throw new InvalidArgumentException('上傳已逾時或分段順序已變更，請重新選擇檔案。');
    }
    $temp = $stage.$id.'.part';
    try {
        $out = @fopen($temp,$offset===0?'xb':'r+b');
        if ($out===false) throw new RuntimeException('Cannot open upload staging file');
        $part = null;
        try {
            if (fstat($out)['size']!==$offset || fseek($out,$offset)!==0) throw new RuntimeException('Unexpected staging offset');
            $part = @fopen($file['tmp_name'],'rb');
            if ($part===false || stream_copy_to_stream($part,$out)!==$file['size'] || !fflush($out)) {
                throw new RuntimeException('Cannot write complete upload part');
            }
        } finally {
            if (is_resource($part)) fclose($part);
            fclose($out);
        }
        $next = $offset + $file['size'];
        if ($next<$size) {
            $session['download_upload']['received'] = $next;
            return ['id'=>$id,'received'=>$next,'url'=>null,'filename'=>null];
        }
        $name = publishDownload($temp,$dir,$id,$upload['filename'],$size);
        @unlink($temp);
        unset($session['download_upload']);
        return ['id'=>$id,'received'=>$next,'url'=>'/program/0/'.rawurlencode($name),'filename'=>$name];
    } catch (Throwable $e) {
        @unlink($temp);
        unset($session['download_upload']);
        throw $e;
    }
}

/** Publish a complete static attachment without ever overwriting an existing file. */
function publishDownload(string $source,string $dir,string $id,string $name,int $size): string
{
    $temp = $dir.'.'.$id.'.part';
    $from = @fopen($source,'rb');
    if ($from===false) throw new RuntimeException('Cannot read staged upload');
    $dest = @fopen($temp,'xb');
    if ($dest===false) {
        fclose($from);
        throw new InvalidArgumentException('下載資料夾無法建立檔案，請檢查權限或容量。');
    }
    try {
        if (@stream_copy_to_stream($from,$dest)!==$size || !@fflush($dest)) {
            throw new InvalidArgumentException('下載資料夾寫入失敗，請檢查權限或容量。');
        }
        fclose($dest);
        // Reserve exactly one unused name, then replace only our reservation.
        $reservation = @fopen($dir.$name,'xb');
        if ($reservation===false && file_exists($dir.$name)) {
            $name = pathinfo($name,PATHINFO_FILENAME).'-'.substr($id,0,10).'.'.pathinfo($name,PATHINFO_EXTENSION);
            $reservation = @fopen($dir.$name,'xb');
        }
        if ($reservation===false) throw new InvalidArgumentException('下載資料夾無法建立檔名，原有檔案未覆寫。');
        fclose($reservation);
        if (!@rename($temp,$dir.$name)) {
            @unlink($dir.$name);
            throw new InvalidArgumentException('下載資料夾無法發布檔案。');
        }
        return $name;
    } finally {
        fclose($from);
        if (is_resource($dest)) fclose($dest);
        @unlink($temp);
    }
}
