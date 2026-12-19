"""Temporary live smoke for whole-file uploads. No site records are changed."""
import ftplib
import hashlib
import io
import json
import os
from pathlib import Path
import secrets
import ssl
import time
import urllib.error
import urllib.request

secret = secrets.token_hex(32)
tag = secrets.token_hex(20)
probe = f'upload-check-{tag}.php'
file = f'upload-check-{tag}.txt'
source = Path('download-storage.php').read_text(encoding='utf8')
source = source.split('declare(strict_types=1);', 1)[1].replace('__DIR__', 'dirname(__DIR__)')
php = r"""<?php
declare(strict_types=1);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
    time() > filemtime(__FILE__) + 300 ||
    !hash_equals('__NONCE__', (string)($_SERVER['HTTP_X_UPLOAD_SMOKE'] ?? ''))) {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
""".replace('__NONCE__', secret) + source + r"""
if (isset($_GET['limit'])) {
    echo json_encode(['file_limit'=>downloadUploadLimit()]);
    exit;
}
try {
    $file = $_FILES['file'] ?? [];
    if (isset($file['name'])) $file['name'] = '__FIXTURE__';
    echo json_encode(uploadDownloadFile($file, (int)($_SERVER['CONTENT_LENGTH'] ?? 0)), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Whole upload smoke: '.$e->getMessage());
    http_response_code($e instanceof DownloadUploadTooLarge ? 413 : 422);
    echo '{"error":"Whole-file upload failed"}';
}
""".replace('__FIXTURE__', file)

def setting(key):
    return os.environ[key].rstrip('\r\n')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

base = 'https://www.renju.org.tw'
opener = urllib.request.build_opener(NoRedirect())
headers = {'X-Upload-Smoke': secret}
target = f'{base}/rank/{probe}'
last = None
for attempt in range(3):
    try:
        ftp = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=22)
        ftp.connect(setting('FTP_SERVER'), 21)
        break
    except (OSError, EOFError) as exc:
        ftp.close()
        last = exc
else:
    raise SystemExit(f'FTPS is unavailable: {type(last).__name__}')
with ftp:
    ftp.login(setting('FTP_USERNAME'), setting('FTP_PASSWORD'))
    ftp.prot_p()
    directory = setting('FTP_SERVER_DIR').strip().replace('\\', '/')
    if directory:
        ftp.cwd(directory)
    base_dir = ftp.pwd()
    ftp.cwd('rank')
    ftp.storbinary(f'STOR {probe}', io.BytesIO(php.encode()))
    try:
        with opener.open(urllib.request.Request(target+'?limit=1', data=b'', headers=headers), timeout=25) as response:
            limit = json.load(response)['file_limit']
        print(f'Configured single-file limit: {limit} bytes.', flush=True)
        if limit <= 0:
            raise SystemExit('PHP does not allow a non-empty upload.')
        # Begin with a meaningful large test, but cap this synthetic check at 16 MiB.
        sizes = list(dict.fromkeys(min(limit, n * 1048576) for n in (16, 4, 1)))
        for size in sizes:
            payload = (b'whole-file uncompressed upload\n' * (size // 31 + 2))[:size]
            boundary = 'check' + secrets.token_hex(12)
            body = (f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="test.txt"\r\n'
                    'Content-Type: text/plain\r\n\r\n').encode() + payload + f'\r\n--{boundary}--\r\n'.encode()
            request = urllib.request.Request(target, data=body, headers={
                **headers, 'Content-Type': 'multipart/form-data; boundary=' + boundary})
            start = time.monotonic()
            try:
                with opener.open(request, timeout=60) as response:
                    result = json.load(response)
            except urllib.error.HTTPError as error:
                print(f'One-request sample {size} bytes: HTTP {error.code}.', flush=True)
                if error.code == 413:
                    continue
                raise SystemExit('Unexpected whole-file smoke response.') from None
            elapsed = time.monotonic() - start
            assert result['url'] == '/program/0/' + file and result['received'] == len(payload) == size
            with opener.open(base + result['url'], timeout=60) as response:
                assert (response.headers.get('Content-Disposition') or '').startswith('attachment')
                assert hashlib.file_digest(response, 'sha256').digest() == hashlib.sha256(payload).digest()
            print(f'Production whole-file smoke passed: {size} bytes, 1 POST, {elapsed:.2f} seconds; exact download.', flush=True)
            break
        else:
            raise SystemExit('No single-request sample accepted.')
    finally:
        ftp.cwd(base_dir)
        ftp.cwd('rank')
        ftp.delete(probe)
        print('Temporary probe removed.', flush=True)
        ftp.cwd(base_dir)
        ftp.cwd('program/0')
        if file in {name.rsplit('/', 1)[-1] for name in ftp.nlst()}:
            ftp.delete(file)
            print('Synthetic download removed.', flush=True)
