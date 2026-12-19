<?php
declare(strict_types=1);

function tq(PDO $db, string $sql, array $args=[]): PDOStatement {
    $q=$db->prepare($sql);
    $q->execute($args);
    return $q;
}
function rows(PDO $db,string $sql,array $args=[]): array {
    return tq($db,$sql,$args)->fetchAll(PDO::FETCH_ASSOC);
}
function packTeach($data): string {
    return json_encode($data, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES, 1024);
}
function unpackTeach(string $data) {
    return json_decode($data,true,1024,JSON_THROW_ON_ERROR);
}
function teachCheck($ok,string $message='資料格式錯誤'): void {
    if (!$ok) throw new DomainException($message);
}
function teachList(PDO $db,bool $admin): array {
    $items=$admin ? rows($db,'SELECT a.id,a.title,a.category,a.series,a.ver,a.visible,a.removed,a.live,
        (SELECT COUNT(*) FROM teach_block b WHERE b.article=a.id AND JSON_UNQUOTE(JSON_EXTRACT(b.payload,\'$.type\'))=\'board\') boards
        FROM teach_article a ORDER BY a.pos,a.id')
        : rows($db,'SELECT a.id,r.title,r.category,r.series FROM teach_article a JOIN teach_revision r ON a.live=r.id
            WHERE a.visible=1 AND a.removed=0 ORDER BY a.pos,a.id');
    $cats=rows($db,'SELECT id,name FROM teach_category ORDER BY pos,id');
    $series=rows($db,'SELECT id,name,category FROM teach_series ORDER BY pos,id');
    if (!$admin) {
        $cats=array_values(array_filter($cats,fn($v)=>in_array($v['id'],array_column($items,'category'))));
        $series=array_values(array_filter($series,fn($v)=>in_array($v['id'],array_column($items,'series'))));
    }
    return compact('items','cats','series');
}
function teachDraft(PDO $db,int $id): array {
    $a=tq($db,'SELECT id,ver,title,category,series,format_json FROM teach_article WHERE id=? AND removed=0',[$id])->fetch(PDO::FETCH_ASSOC);
    teachCheck($a,'找不到教學');
    $a['format']=unpackTeach($a['format_json']);
    unset($a['format_json']);
    $a['blocks']=array_map('unpackTeach',tq($db,'SELECT payload FROM teach_block WHERE article=? ORDER BY pos',[$id])->fetchAll(PDO::FETCH_COLUMN));
    return $a;
}
function teachLive(PDO $db,int $id): array {
    $data=tq($db,'SELECT r.snapshot FROM teach_article a JOIN teach_revision r ON a.live=r.id WHERE a.id=? AND a.visible=1 AND a.removed=0',[$id])->fetchColumn();
    teachCheck($data,'教學尚未公開');
    return unpackTeach($data);
}
function teachImage(PDO $db,bool $admin): void {
    $id=(int)($_GET['image']??0);
    $image=tq($db,'SELECT mime,bytes FROM teach_image WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    if (!$admin && $image) {
        $article=teachLive($db,(int)($_GET['article']??0));
        teachCheck(in_array($id,array_column($article['blocks'],'image'),true),'找不到圖片');
    }
    teachCheck($image,'找不到圖片');
    header('Content-Type: '.$image['mime']);
    header('X-Content-Type-Options: nosniff');
    echo $image['bytes'];
}
function teachChange(PDO $db,array $p,string $author): array {
    $op=$p['op']??'';
    $id=(int)($p['id']??0);
    if ($op==='list') return teachList($db,true);
    if ($op==='draft') return teachDraft($db,$id);
    if ($op==='history') return rows($db,'SELECT id,created,author,title FROM teach_revision WHERE article=? ORDER BY id DESC',[$id]);
    if ($op==='revision') {
        $result=tq($db,'SELECT snapshot FROM teach_revision WHERE article=? AND id=?',[$id,(int)$p['revision']])->fetchColumn();
        teachCheck($result,'版本不存在');
        return unpackTeach($result);
    }
    if ($op==='image') {
        $data=base64_decode($p['data'],true);
        teachCheck($data && strlen($data)<=3145728,'圖片上限 3 MB');
        $info=@getimagesizefromstring($data);
        teachCheck($info && in_array($info['mime'],['image/jpeg','image/png','image/webp'],true) && $info[0]*$info[1]<=25000000,'請使用 JPG、PNG 或 WebP 圖片');
        tq($db,'INSERT INTO teach_image(mime,bytes) VALUES(?,?)',[$info['mime'],$data]);
        return ['image'=>(int)$db->lastInsertId()];
    }
    if (in_array($op,['group','removeGroup','order'],true)) {
        $kind=$p['kind'];
        teachCheck(in_array($kind,['category','series'],true)||($op==='order' && $kind==='article'));
        $table='teach_'.$kind;
        if ($op==='order') {
            foreach (array_values($p['ids']) as $pos=>$key) tq($db,"UPDATE $table SET pos=? WHERE id=?",[$pos+1,(int)$key]);
        } elseif ($op==='removeGroup') {
            // Drafts and published copies may belong to different groups.
            $db->query("SELECT id FROM $table WHERE id=$id FOR UPDATE");
            teachCheck(!tq($db,"SELECT a.id FROM teach_article a LEFT JOIN teach_revision r ON a.live=r.id WHERE a.$kind=? OR r.$kind=? LIMIT 1",[$id,$id])->fetchColumn(),'仍有教學使用此分類或系列');
            if ($kind==='category') teachCheck(!tq($db,'SELECT id FROM teach_series WHERE category=? LIMIT 1',[$id])->fetchColumn(),'請先移除系列');
            tq($db,"DELETE FROM $table WHERE id=?",[$id]);
        } else {
            $name=trim($p['name']);
            teachCheck($name!=='' && strlen($name)<=100,'請輸入名稱，最多 100 位元組');
            if ($id) tq($db,"UPDATE $table SET name=? WHERE id=?",[$name,$id]);
            elseif ($kind==='category') tq($db,'INSERT INTO teach_category(name,pos) VALUES(?,2147483647)',[$name]);
            else tq($db,'INSERT INTO teach_series(name,category,pos) VALUES(?,?,2147483647)',[$name,(int)$p['category']]);
        }
        return [];
    }
    if ($id) {
        $row=tq($db,'SELECT ver,live,removed FROM teach_article WHERE id=? FOR UPDATE',[$id])->fetch(PDO::FETCH_ASSOC);
        teachCheck($row && (int)$row['ver']===(int)$p['ver'],'文章已變更，請保留目前內容並重新載入');
        if ($op==='trash'||$op==='recover') {
            tq($db,'UPDATE teach_article SET removed=?,visible=0,ver=ver+1 WHERE id=?',[(int)($op==='trash'),$id]);
            return [];
        }
        teachCheck(!$row['removed'],'教學已刪除');
        if ($op==='visible') {
            teachCheck($row['live'],'請先發布教學');
            tq($db,'UPDATE teach_article SET visible=?,ver=ver+1 WHERE id=?',[(int)(bool)$p['visible'],$id]);
            return [];
        }
    }
    teachCheck(in_array($op,['save','publish'],true));
    $a=$p['doc'];
    $title=trim($a['title']);
    $category=(int)$a['category'];
    $series=(int)$a['series']?:null;
    teachCheck($category && tq($db,'SELECT id FROM teach_category WHERE id=? FOR UPDATE',[$category])->fetchColumn(),'請選擇分類');
    if ($series) teachCheck(tq($db,'SELECT id FROM teach_series WHERE id=? AND category=? FOR UPDATE',[$series,$category])->fetchColumn(),'系列不屬於此分類');
    teachCheck(strlen($title)<=200 && is_array($a['blocks']) && count($a['blocks'])<=500,'標題或區塊過多');
    if ($op==='publish') teachCheck($title!=='' && count($a['blocks']),'請填寫標題並新增內容');
    $args=[$title,$category,$series,packTeach($a['format']),$author];
    if (!$id) {
        tq($db,'INSERT INTO teach_article(title,category,series,format_json,author,pos) VALUES(?,?,?,?,?,2147483647)',$args);
        $id=(int)$db->lastInsertId();
    } else {
        tq($db,'UPDATE teach_article SET title=?,category=?,series=?,format_json=?,author=?,ver=ver+1 WHERE id=?',[...$args,$id]);
        tq($db,'DELETE FROM teach_block WHERE article=?',[$id]);
    }
    foreach ($a['blocks'] as $pos=>$b) {
        teachCheck(in_array($b['type'],['text','heading','board','image','table','line','fold','video'],true));
        if ($op==='publish' && $b['type']==='image') teachCheck(!empty($b['image']) && tq($db,'SELECT id FROM teach_image WHERE id=?',[(int)$b['image']])->fetchColumn(),'請選擇圖片');
        if ($b['type']==='board') teachCheck(isset($b['game']['root']['children']) && count($b['game']['board'])===225,'棋盤資料不完整');
        tq($db,'INSERT INTO teach_block(article,pos,payload) VALUES(?,?,?)',[$id,$pos,packTeach($b)]);
    }
    if ($op==='publish') {
        tq($db,'INSERT INTO teach_revision(article,author,title,category,series,snapshot) VALUES(?,?,?,?,?,?)',[$id,$author,$title,$category,$series,packTeach(teachDraft($db,$id))]);
        tq($db,'UPDATE teach_article SET live=?,visible=1 WHERE id=?',[$db->lastInsertId(),$id]);
    }
    return ['id'=>$id,'ver'=>(int)($row['ver']??0)+1];
}
