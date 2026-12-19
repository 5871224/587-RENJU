"""Temporary aggregate-only functional check under the production deployment identity."""
import ftplib
import io
import json
import os
import secrets
import ssl
import urllib.error
import urllib.request

secret = secrets.token_hex(32)
name = 'teaching-read-check-' + secrets.token_hex(24) + '.php'
php = r"""<?php
declare(strict_types=1);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
    time() > filemtime(__FILE__) + 300 ||
    !hash_equals('__NONCE__', (string)($_SERVER['HTTP_X_TEACH_CHECK'] ?? ''))) {
    http_response_code(404);
    exit;
}
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
require dirname(__DIR__).'/db.php';
require dirname(__DIR__).'/teach/storage.php';
function describe(Throwable $e): array {
    $m=$e->getMessage();
    $info=['exception'=>get_class($e),'code'=>$e->getCode(),'line'=>$e->getLine()];
    if($e instanceof PDOException){
        $info['driverCode']=$e->errorInfo[1]??null;
        if(preg_match('/function (?:[a-z0-9_]+\.)?([a-z0-9_]+) does not exist/i',$m,$match)) $info['function']=$match[1];
        elseif(preg_match("/Unknown column '([a-z0-9_.]+)'/i",$m,$match))$info['unknown_column']=$match[1];
        elseif(preg_match('/JSON[^:]{0,40}(invalid|syntax|depth)/i',$m,$match))$info['reason']='json '.$match[1];
        else $info['kind']=substr($m,0,27);
    }
    if($e instanceof JsonException || $e instanceof TypeError || $e instanceof Error) {
       if(preg_match('/^Call to undefined function ([a-z0-9_]+)\(/i',$m,$match)) $info['function']=$match[1];
       elseif($e instanceof JsonException) $info['json']=$m;
    }
    return $info;
}
function teachLogSummary(): array {
    $result=[];
    foreach(array_unique([__DIR__.'/error_log',dirname(__DIR__).'/error_log',ini_get('error_log')]) as $file){
       if(!$file || !str_starts_with($file,'/') || !is_file($file) || !is_readable($file))continue;
       $f=@fopen($file,'rb');
       if(!$f)continue;
       @fseek($f,max(0,filesize($file)-18000));
       $log=stream_get_contents($f,18000);
       fclose($f);
       foreach(preg_split('/\R/',$log?:'') as $line){
           if(!str_contains($line,'teach admin:'))continue;
           if(preg_match('/SQLSTATE\[([A-Z0-9]+)\].*?:\s*(\d+)/',$line,$m)) $entry='sql '.$m[1].' '.$m[2];
           elseif(preg_match('/(Syntax error|Malformed UTF-8|Maximum stack depth exceeded|cannot be empty)/i',$line,$m))$entry=$m[1];
           elseif(preg_match('/undefined function ([a-z0-9_]+)\(/i',$line,$m))$entry='undefined function '.$m[1];
           else $entry='other';
           $result[$entry]=($result[$entry]??0)+1;
       }
    }
    return $result;
}
$report=['recentErrors'=>teachLogSummary()];
try{
    $db=connectDatabase('renjuorg_587');
    $db->exec('SET TRANSACTION READ ONLY');
    $db->beginTransaction();
    try {
        $result=teachChange($db,['op'=>'list'],'');
        $report['list']=['articles'=>count($result['items']),'categories'=>count($result['cats']),'bytes'=>strlen(packTeach($result))];
    }catch(Throwable $e){$report['listError']=describe($e);}
    $all=rows($db,'SELECT id FROM teach_article WHERE removed=0 ORDER BY id LIMIT 200');
    $report['rawArticleCount']=count($all);$report['articleRead']=0;$report['articleErrors']=[];
    foreach($all as $a){
        try{
            $document=teachChange($db,['op'=>'article','id'=>(int)$a['id']],'');
            packTeach($document);$report['articleRead']++;
        }catch(Throwable $e){$report['articleErrors'][]=describe($e);}
    }
    $db->rollBack();
}catch(Throwable $e){$report['connectionOrScanError']=describe($e);}
echo json_encode($report,JSON_THROW_ON_ERROR);
""".replace('__NONCE__',secret)

def env(k):
    return os.environ[k].rstrip('\r\n')

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None
for _ in range(3):
    try:
        ftp=ftplib.FTP_TLS(context=ssl.create_default_context(),timeout=22)
        ftp.connect(env('FTP_SERVER'),21)
        break
    except (OSError,EOFError):
        ftp.close()
else:
    raise SystemExit('FTPS is unavailable.')
with ftp:
    ftp.login(env('FTP_USERNAME'),env('FTP_PASSWORD'))
    ftp.prot_p()
    directory=env('FTP_SERVER_DIR').strip().replace('\\','/')
    if directory: ftp.cwd(directory)
    ftp.cwd('rank')
    try:
        ftp.storbinary(f'STOR {name}',io.BytesIO(php.encode()))
        request=urllib.request.Request('https://www.renju.org.tw/rank/'+name,data=b'',
            headers={'X-Teach-Check':secret})
        try:
            with urllib.request.build_opener(NoRedirect()).open(request,timeout=45) as response:
                result=json.load(response)
        except urllib.error.HTTPError as err:
            raise SystemExit(f'Teaching diagnostic HTTP {err.code}') from None
        print(json.dumps(result,ensure_ascii=False),flush=True)
    finally:
        if name in {path.rsplit('/',1)[-1] for path in ftp.nlst()}:
            ftp.delete(name)
            print('Temporary check removed.',flush=True)
