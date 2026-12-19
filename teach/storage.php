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
    if ($admin) {
        $items=rows($db,'SELECT a.id,a.title,a.category,a.ver,a.visible,r.category liveCategory
            FROM teach_article a LEFT JOIN teach_revision r ON a.live=r.id WHERE a.removed=0 ORDER BY a.pos,a.id');
        // A move tree can exceed the database JSON functions' nesting limit even
        // when valid for the teaching editor. Count with the same decoder as article reads.
        $counts=[];
        $blocks=tq($db,'SELECT b.article,b.payload FROM teach_block b INNER JOIN teach_article a ON a.id=b.article WHERE a.removed=0');
        while($row=$blocks->fetch(PDO::FETCH_ASSOC)){
            try {
                $block=unpackTeach($row['payload']);
                $embedded=$block['boards']??[];
                $n=($block['type']??'')==='board'?1:(is_array($embedded)?count($embedded):0);
                $article=(int)$row['article'];
                $counts[$article]=($counts[$article]??0)+$n;
            } catch(JsonException $e) {
                // An unreadable individual block must not prevent access to the rest of the list.
                error_log('teach list: unreadable block for article '.(int)$row['article'].' ('.$e->getCode().')');
            }
        }
        $blocks->closeCursor();
        foreach($items as &$item) $item['boards']=$counts[(int)$item['id']]??0;
        unset($item);
    } else {
        $items=rows($db,'SELECT a.id,COALESCE(NULLIF(IF(a.live IS NULL,a.title,r.title),\'\'),\'未命名教學\') title,IF(a.live IS NULL,a.category,r.category) category FROM teach_article a LEFT JOIN teach_revision r ON a.live=r.id
            WHERE a.visible=1 AND a.removed=0 ORDER BY a.pos,a.id');
    }
    $cats=rows($db,'SELECT id,name FROM teach_category WHERE pos>=0 ORDER BY pos,id');
    if (!$admin) {
        $cats=array_values(array_filter($cats,fn($v)=>in_array($v['id'],array_column($items,'category'))));
    }
    return compact('items','cats');
}
function teachArticle(PDO $db,int $id): array {
    $a=tq($db,'SELECT id,ver,title,category,visible FROM teach_article WHERE id=? AND removed=0',[$id])->fetch(PDO::FETCH_ASSOC);
    teachCheck($a,'找不到教學');
    $a['visible']=(bool)$a['visible'];
    $a['blocks']=array_map('unpackTeach',tq($db,'SELECT payload FROM teach_block WHERE article=? ORDER BY pos',[$id])->fetchAll(PDO::FETCH_COLUMN));
    return $a;
}
function teachLive(PDO $db,int $id): array {
    $row=tq($db,'SELECT a.live,r.snapshot FROM teach_article a LEFT JOIN teach_revision r ON a.live=r.id WHERE a.id=? AND a.visible=1 AND a.removed=0',[$id])->fetch(PDO::FETCH_ASSOC);
    teachCheck($row,'教學尚未公開');
    // Keep the original public snapshot until its owner edits or republishes it.
    if ($row['live']) {
        $saved=unpackTeach($row['snapshot']);
        return array_intersect_key($saved,array_flip(['id','title','category','blocks']));
    }
    $a=teachArticle($db,$id);
    unset($a['ver'],$a['visible']);
    return $a;
}
function teachCanPublish(string $title,array $blocks): void {
    teachCheck(trim($title)!=='' && count($blocks),'請先填寫教學名稱並新增區塊');
}
function teachImage(PDO $db,bool $admin): void {
    $id=(int)($_GET['image']??0);
    $image=tq($db,'SELECT mime,bytes FROM teach_image WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
    if (!$admin && $image) {
        $article=teachLive($db,(int)($_GET['article']??0));
        $allowed=in_array($id,array_column($article['blocks'],'image'),true);
        foreach ($article['blocks'] as $b) {
            if (str_contains($b['html']??'', 'src="/rank/teaching.php?image='.$id.'"')) $allowed=true;
        }
        teachCheck($allowed,'找不到圖片');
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
    if ($op==='article') return teachArticle($db,$id);
    if ($op==='image') {
        $data=base64_decode($p['data'],true);
        teachCheck($data && strlen($data)<=3145728,'圖片上限 3 MB');
        $info=@getimagesizefromstring($data);
        teachCheck($info && in_array($info['mime'],['image/jpeg','image/png','image/webp'],true) && $info[0]*$info[1]<=25000000,'請使用 JPG、PNG 或 WebP 圖片');
        tq($db,'INSERT INTO teach_image(mime,bytes) VALUES(?,?)',[$info['mime'],$data]);
        return ['image'=>(int)$db->lastInsertId()];
    }
    if ($op==='order') {
        $categoryOrder=($p['kind']??'')==='category';
        teachCheck($categoryOrder||($p['kind']??'')==='article');
        $table=$categoryOrder?'teach_category':'teach_article';
        $filter=$categoryOrder?'pos>=0':'removed=0';
        $current=array_map('intval',tq($db,"SELECT id FROM $table WHERE $filter ORDER BY pos,id FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN));
        $ids=array_map('intval',array_values($p['ids']));
        $before=array_map('intval',array_values($p['before']??[]));
        teachCheck($current===$before,'清單已變更，請重新整理後排序');
        $keys=$ids;
        sort($keys);sort($current);
        teachCheck($keys===$current,'排序清單不完整');
        // Move the lesson and update the order in the same transaction.
        if (!$categoryOrder && $id) {
            $category=(int)($p['category']??0);
            $article=tq($db,'SELECT category,ver FROM teach_article WHERE id=? AND removed=0',[$id])->fetch(PDO::FETCH_ASSOC);
            teachCheck($article && (int)$article['ver']===(int)($p['ver']??-1),'教學已變更，請重新整理');
            if ($category!==(int)$article['category']) {
                teachCheck(tq($db,'SELECT id FROM teach_category WHERE id=? AND pos>=0 FOR UPDATE',[$category])->fetchColumn(),'分類已移除');
                tq($db,'UPDATE teach_article SET category=?,live=NULL,ver=ver+1 WHERE id=?',[$category,$id]);
            }
        }
        $q=$db->prepare("UPDATE $table SET pos=? WHERE id=?");
        foreach ($ids as $pos=>$key) $q->execute([$pos+1,$key]);
        return teachList($db,true);
    }
    if ($op==='category'||$op==='removeCategory') {
        if ($id) teachCheck(tq($db,'SELECT id FROM teach_category WHERE id=? AND pos>=0 FOR UPDATE',[$id])->fetchColumn(),'分類已移除');
        if ($op==='removeCategory') {
            teachCheck($id>0);
            teachCheck(!tq($db,'SELECT a.id FROM teach_article a LEFT JOIN teach_revision r ON a.live=r.id WHERE a.removed=0 AND (a.category=? OR r.category=?) LIMIT 1',[$id,$id])->fetchColumn(),'仍有教學使用此分類');
            // Negative positions retire categories without breaking existing foreign keys.
            tq($db,'UPDATE teach_category SET pos=-1 WHERE id=?',[$id]);
        } else {
            $name=trim($p['name']??'');
            teachCheck($name!=='' && preg_match('/^.{1,100}$/uD',$name),'分類名稱請輸入 1 到 100 字');
            if ($id) tq($db,'UPDATE teach_category SET name=? WHERE id=?',[$name,$id]);
            else tq($db,'INSERT INTO teach_category(name,pos) VALUES(?,2147483647)',[$name]);
        }
        return teachList($db,true);
    }
    if ($id) {
        $row=tq($db,'SELECT ver,visible,removed FROM teach_article WHERE id=? FOR UPDATE',[$id])->fetch(PDO::FETCH_ASSOC);
        teachCheck($row && (int)$row['ver']===(int)$p['ver'],'文章已變更，請保留目前內容並重新載入');
        teachCheck(!$row['removed'],'教學已刪除');
        if ($op==='rename') {
            $title=trim($p['title']??'');
            teachCheck($title!=='' && strlen($title)<=200,'請填寫教學名稱，長度上限為 200 位元組');
            tq($db,'UPDATE teach_article SET title=?,live=NULL,ver=ver+1 WHERE id=?',[$title,$id]);
            return teachList($db,true);
        }
        if ($op==='delete') {
            tq($db,'UPDATE teach_article SET removed=1,visible=0,ver=ver+1 WHERE id=?',[$id]);
            return teachList($db,true);
        }
        if ($op==='visible') {
            if (!empty($p['visible'])) {
                $doc=teachArticle($db,$id);
                teachCanPublish($doc['title'],$doc['blocks']);
            }
            tq($db,'UPDATE teach_article SET visible=?,live=NULL,ver=ver+1 WHERE id=?',[(int)(bool)$p['visible'],$id]);
            return [];
        }
    }
    teachCheck($op==='save','請重新整理編輯頁');
    $a=$p['doc'];
    $title=trim($a['title']);
    $category=(int)$a['category'];
    teachCheck($category && tq($db,'SELECT id FROM teach_category WHERE id=? AND pos>=0 FOR UPDATE',[$category])->fetchColumn(),'請選擇分類');
    teachCheck(strlen($title)<=200 && is_array($a['blocks']) && count($a['blocks'])<=500,'標題或區塊過多');
    $visible=(int)!empty($a['visible']);
    if ($visible && empty($row['visible'])) teachCanPublish($title,$a['blocks']);
    $args=[$title,$category,'{}',$author,$visible];
    if (!$id) {
        tq($db,'INSERT INTO teach_article(title,category,format_json,author,visible,pos) VALUES(?,?,?,?,?,2147483647)',$args);
        $id=(int)$db->lastInsertId();
    } else {
        tq($db,'UPDATE teach_article SET title=?,category=?,format_json=?,author=?,visible=?,live=NULL,ver=ver+1 WHERE id=?',[...$args,$id]);
        tq($db,'DELETE FROM teach_block WHERE article=?',[$id]);
    }
    foreach ($a['blocks'] as $pos=>$b) {
        teachCheck(in_array($b['type'],['section','fold','video','text','image','board','heading','table','line'],true));
        foreach (($b['boards']??[]) as $board) {
            teachCheck(isset($board['game']['root']['children']) && count($board['game']['board'])===225,'棋盤資料不完整');
        }
        tq($db,'INSERT INTO teach_block(article,pos,payload) VALUES(?,?,?)',[$id,$pos,packTeach($b)]);
    }
    return ['id'=>$id,'ver'=>(int)($row['ver']??0)+1];
}
