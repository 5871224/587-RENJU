"""One-use production test for the filesystem uploader; only synthetic data."""
import ftplib
import http.cookiejar
import io
import json
import os
from pathlib import Path
import secrets
import ssl
import urllib.error
import urllib.parse
import urllib.request

nonce = secrets.token_hex(32)
tag = secrets.token_hex(20)
probe = 'upload-check-' + tag + '.php'
file = 'upload-check-' + tag + '.txt'
source = Path('download-storage.php').read_text(encoding='utf8')
source = source.split('declare(strict_types=1);', 1)[1].replace('__DIR__', 'dirname(__DIR__)')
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
session_start();
""".replace('__NONCE__', nonce) + source + r"""
try {
    echo json_encode(uploadDownloadPart([
        'name'=>'__FILE_NAME__','size'=>$_POST['size'] ?? null,
        'offset'=>$_POST['offset'] ?? null,'id'=>$_POST['id'] ?? '',
    ],$_FILES['part'] ?? [],$_SESSION), JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('Upload smoke: '.$e->getMessage());
    http_response_code(422);
    echo '{"error":"Filesystem upload smoke failed"}';
}
""".replace('__FILE_NAME__', file)

def setting(key):
    return os.environ[key].rstrip('\r\n')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

base = 'https://www.renju.org.tw'
opener = urllib.request.build_opener(NoRedirect(), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
boundary = 'check' + secrets.token_hex(12)
payload = b'filesystem-upload-smoke\n' * 14250
part_size = 262144
with ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=35) as ftp:
    ftp.connect(setting('FTP_SERVER'), 21)
    ftp.login(setting('FTP_USERNAME'), setting('FTP_PASSWORD'))
    ftp.prot_p()
    directory = setting('FTP_SERVER_DIR').strip().replace('\\', '/')
    if directory:
        ftp.cwd(directory)
    base_dir = ftp.pwd()
    ftp.cwd('rank')
    ftp.storbinary(f'STOR {probe}', io.BytesIO(php.encode()))
    try:
        ident = ''
        for offset in range(0, len(payload), part_size):
            fields = {'probe': nonce, 'size': len(payload), 'offset': offset, 'id': ident}
            body = ''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'
                           for k, v in fields.items()).encode()
            part = payload[offset:offset+part_size]
            body += (f'--{boundary}\r\nContent-Disposition: form-data; name="part"; filename="part.bin"\r\n'
                     'Content-Type: application/octet-stream\r\n\r\n').encode() + part + f'\r\n--{boundary}--\r\n'.encode()
            request = urllib.request.Request(base + '/rank/' + probe, data=body, method='POST', headers={
                'Content-Type': 'multipart/form-data; boundary=' + boundary, 'Cache-Control': 'no-store'})
            try:
                with opener.open(request, timeout=30) as response:
                    result = json.load(response)
            except urllib.error.HTTPError as error:
                raise SystemExit(f'Filesystem upload smoke HTTP {error.code}') from None
            assert result['received'] == offset + len(part)
            assert not ident or ident == result['id']
            ident = result['id']
            assert bool(result['url']) == (result['received'] == len(payload))
        assert result['url'] == '/program/0/' + urllib.parse.quote(file)
        with opener.open(base + result['url'], timeout=30) as response:
            assert (response.headers.get('Content-Disposition') or '').startswith('attachment')
            assert response.read(len(payload)+1) == payload
        print(f'Production filesystem smoke passed: {len(payload)} bytes, 2 parts, raw upload and exact attachment read-back.')
    finally:
        ftp.cwd(base_dir)
        ftp.cwd('rank')
        ftp.delete(probe)
        print('Temporary probe removed via FTPS.')
        ftp.cwd(base_dir)
        ftp.cwd('program/0')
        if file in {name.rsplit("/", 1)[-1] for name in ftp.nlst()}:
            ftp.delete(file)
            print('Synthetic download removed via FTPS.')
