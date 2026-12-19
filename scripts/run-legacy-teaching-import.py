"""Run the one-time, transactional import through the existing deployment channel."""
import base64
import ftplib
import io
import json
import os
from pathlib import Path
import secrets
import ssl
import sys
import urllib.error
import urllib.request

secret = secrets.token_hex(32)
probe = 'lesson-import-'+secrets.token_hex(24)+'.php'
manifest = Path(sys.argv[1]).read_bytes()
importer = Path('scripts/import-legacy-teaching.php').read_text().split('declare(strict_types=1);',1)[1]
php = r"""<?php
declare(strict_types=1);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
    time() > filemtime(__FILE__) + 300 ||
    !hash_equals('__NONCE__', (string)($_SERVER['HTTP_X_LESSON_IMPORT'] ?? ''))) {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
require dirname(__DIR__).'/db.php';
require dirname(__DIR__).'/teach/storage.php';
""".replace('__NONCE__',secret)+importer+r"""
try{
    $db=connectDatabase('renjuorg_587');
    $got=tq($db,'SELECT GET_LOCK(?, 15)',['renju-legacy-teaching-import'])->fetchColumn();
    teachCheck((int)$got===1,'另一個教學匯入正在執行');
    try {
        echo packTeach(importLegacyTeaching($db,unpackTeach(base64_decode('__PAYLOAD__',true)),dirname(__DIR__)));
    } finally {
        tq($db,'SELECT RELEASE_LOCK(?)',['renju-legacy-teaching-import']);
    }
}catch(Throwable $e){
    error_log('Legacy teaching import: '.$e->getMessage());
    http_response_code(422);
    echo packTeach(['error'=>$e instanceof DomainException?$e->getMessage():'匯入交易失敗：'.get_class($e).' / '.$e->getCode()]);
}
""".replace('__PAYLOAD__', base64.b64encode(manifest).decode('ascii'))

def env(key):
    return os.environ[key].rstrip('\r\n')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

opener=urllib.request.build_opener(NoRedirect())
for _ in range(3):
    try:
        ftp=ftplib.FTP_TLS(context=ssl.create_default_context(),timeout=24)
        ftp.connect(env('FTP_SERVER'),21)
        break
    except (OSError,EOFError):
        ftp.close()
else:
    raise SystemExit('FTPS is unavailable; no data was written.')
with ftp:
    ftp.login(env('FTP_USERNAME'),env('FTP_PASSWORD'))
    ftp.prot_p()
    directory=env('FTP_SERVER_DIR').strip().replace('\\','/')
    if directory: ftp.cwd(directory)
    ftp.cwd('rank')
    try:
        ftp.storbinary(f'STOR {probe}',io.BytesIO(php.encode('utf8')))
        target=f'https://www.renju.org.tw/rank/{probe}'
        request=urllib.request.Request(target,data=b'',headers={'X-Lesson-Import':secret})
        try:
            with opener.open(request,timeout=80) as response:
                result=json.load(response)
        except urllib.error.HTTPError as err:
            detail=''
            try: detail=json.loads(err.read(2400)).get('error','')
            except (ValueError,AttributeError): pass
            raise SystemExit(f'Import HTTP {err.code}: {detail}') from None
        assert len(result['inserted'])+len(result['skipped'])==32
        print(json.dumps({
            'newDrafts':len(result['inserted']),'existing':result['skipped'],
            'checkedNew':result['verifiedNew'],'uniqueNewImages':result['distinctNewImages'],
            'warnings':result['warnings'],'publishedUnchanged':result['publicBefore']
        },ensure_ascii=False),flush=True)
    finally:
        if probe in {name.rsplit('/',1)[-1] for name in ftp.nlst()}:
            ftp.delete(probe)
            print('Temporary import entry removed.',flush=True)
