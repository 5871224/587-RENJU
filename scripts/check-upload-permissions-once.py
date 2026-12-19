"""One-time production smoke. No site records or database reads/writes."""
import ftplib
import io
import json
import os
import secrets
import ssl
import urllib.error
import urllib.request

nonce = secrets.token_hex(32)
filename = 'upload-check-' + secrets.token_hex(20) + '.php'
php = r"""<?php
declare(strict_types=1);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
    time() > filemtime(__FILE__) + 300 ||
    !hash_equals('__NONCE__', (string)($_POST['probe'] ?? ''))) {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
function probe(string $path, string $bytes): bool {
    $file = @fopen($path, 'xb');
    if ($file === false) return false;
    try {
        return @fwrite($file, $bytes) === strlen($bytes) && @fflush($file)
            && @file_get_contents($path) === $bytes;
    } finally {
        fclose($file);
        if (!@unlink($path)) error_log('Unable to remove upload smoke fixture');
    }
}
$example = $_FILES['part'] ?? [];
$data = (string)@file_get_contents($example['tmp_name'] ?? '/dev/null');
$dest = dirname(__DIR__).'/program/0/';
$name = '.upload-check-'.bin2hex(random_bytes(12));
echo json_encode([
    'multipart_error' => $example['error'] ?? null,
    'multipart_bytes' => strlen($data),
    'php_temp_write' => probe(sys_get_temp_dir().'/'.$name, $data),
    'download_directory_exists' => is_dir($dest),
    'attachment_configuration_exists' => is_file($dest.'.htaccess'),
    'download_directory_write' => probe($dest.$name, $data),
]);
""".replace('__NONCE__', nonce).encode()

def setting(key):
    return os.environ[key].rstrip('\r\n')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=30) as ftp:
    ftp.connect(setting('FTP_SERVER'), 21)
    ftp.login(setting('FTP_USERNAME'), setting('FTP_PASSWORD'))
    ftp.prot_p()
    directory = setting('FTP_SERVER_DIR').strip().replace('\\', '/')
    if directory:
        ftp.cwd(directory)
    ftp.cwd('rank')
    ftp.storbinary(f'STOR {filename}', io.BytesIO(php))
    try:
        boundary = 'check' + secrets.token_hex(12)
        block = b'upload-permission-check\n' * 11400
        body = (f'--{boundary}\r\nContent-Disposition: form-data; name="probe"\r\n\r\n{nonce}\r\n'
                f'--{boundary}\r\nContent-Disposition: form-data; name="part"; filename="check.txt"\r\n'
                'Content-Type: application/octet-stream\r\n\r\n').encode() + block + f'\r\n--{boundary}--\r\n'.encode()
        url = 'https://www.renju.org.tw/rank/' + filename
        request = urllib.request.Request(url, data=body, method='POST', headers={
            'Content-Type': 'multipart/form-data; boundary=' + boundary, 'Cache-Control': 'no-store'})
        try:
            with urllib.request.build_opener(NoRedirect()).open(request, timeout=20) as response:
                result = json.load(response)
        except urllib.error.HTTPError as error:
            raise SystemExit(f'Upload check HTTP {error.code}; no runtime permission decision.') from None
        clean = {k: result[k] for k in (
            'multipart_error', 'multipart_bytes', 'php_temp_write', 'download_directory_exists',
            'attachment_configuration_exists', 'download_directory_write')}
        print(json.dumps(clean, sort_keys=True))
        if result['multipart_error'] != 0 or result['multipart_bytes'] != len(block):
            raise SystemExit('PHP did not receive the complete multipart sample.')
    finally:
        ftp.delete(filename)
        print('Temporary probe removed via FTPS.')
