<?php
declare(strict_types=1);

/** Insert only missing catalog entries as unpublished drafts; never edit an existing article. */
function importLegacyTeaching(PDO $db, array $data, string $root): array
{
    $articles=$data['articles'];
    $expected=['知識'=>7,'攻守觀念'=>15,'應用及策略'=>7,'實戰'=>3];
    teachCheck(count($articles)===32 && count($data['images'])===111,'匯入清單數量不符');
    $db->beginTransaction();
    try {
        $publicBefore=teachList($db,false);
        $known=rows($db,'SELECT id,name,pos FROM teach_category ORDER BY pos,id FOR UPDATE');
        $entries=rows($db,'SELECT id,title,category,legacy_url,removed,pos FROM teach_article ORDER BY pos,id FOR UPDATE');
        $byUrl=[];
        foreach($entries as $row){
            if($row['legacy_url']!==null && $row['legacy_url']!==''){
                $path=parse_url($row['legacy_url'],PHP_URL_PATH);
                $byUrl['/'.ltrim((string)$path,'/')][]=$row;
            }
        }
        $categories=[];
        $categoryCounts=[];
        $nextCategory=0;
        foreach($known as $cat) if((int)$cat['pos']>=0) $nextCategory=max($nextCategory,(int)$cat['pos']);
        // Do not rename existing categories, nor resurrect a deleted category.
        foreach($expected as $name=>$count){
            $matching=array_values(array_filter($known,fn($row)=>$row['name']===$name && (int)$row['pos']>=0));
            teachCheck(count($matching)<=1,'已有同名分類，請先處理重複：'.$name);
            if($matching){$categories[$name]=(int)$matching[0]['id'];}
        }
        $position=0;
        foreach($entries as $row) $position=max($position,(int)$row['pos']);
        // INT_MAX is the built-in "append" value. A shared value sorts by ID in insertion order.
        $images=array_column($data['images'],null,'id');
        $imageMap=[];
        $inserted=[];
        $skipped=[];
        $seen=[];
        $totals=['boards'=>0,'images'=>0,'tables'=>0];
        foreach($articles as $item){
            $path=$item['url'];
            $name=$item['category'];
            $title=$item['title'];
            teachCheck(preg_match('~^/teach/teach\d{3}\.htm$~D',$path) && !isset($seen[$path]) && isset($expected[$name]),'匯入文章來源不符');
            $seen[$path]=true;
            $categoryCounts[$name]=($categoryCounts[$name]??0)+1;
            if(isset($byUrl[$path])){
                teachCheck(count($byUrl[$path])===1,'多篇文章使用相同的舊網址：'.$path);
                $row=$byUrl[$path][0];
                $skipped[]=['url'=>$path,'id'=>(int)$row['id'],'reason'=>(int)$row['removed']?'removed':'source'];
                continue;
            }
            $category=$categories[$name]??null;
            foreach($entries as $row){
                if($category!==null && (int)$row['category']===$category && trim($row['title'])===trim($title)){
                    $skipped[]=['url'=>$path,'id'=>(int)$row['id'],'reason'=>(int)$row['removed']?'removed':'title'];
                    continue 2;
                }
            }
            if($category===null){
                tq($db,'INSERT INTO teach_category(name,pos) VALUES(?,?)',[$name,$nextCategory=min(2147483647,$nextCategory+1)]);
                $category=$categories[$name]=(int)$db->lastInsertId();
            }
            tq($db,'INSERT INTO teach_article(title,category,pos,author,legacy_url,format_json,visible) VALUES(?,?,?,?,?,?,0)',
                [$title,$category,$position=min(2147483647,$position+1),'舊教學匯入',$path,'{}']);
            $id=(int)$db->lastInsertId();
            $count=['boards'=>0,'images'=>0,'tables'=>0];
            foreach($item['blocks'] as $offset=>$block){
                teachCheck($block['type']==='section','匯入區塊格式不符');
                foreach($block['boards'] as $board){
                    teachCheck(count($board['game']['board'])===225 && isset($board['game']['root']['children'],$board['original']),'棋譜資料不完整');
                    $count['boards']++;
                }
                $block['html']=preg_replace_callback('~src="/__legacy-teach-image__/(\d+)"~',function($match)use($db,$root,$images,&$imageMap,&$count){
                    $count['images']++;
                    $key=(int)$match[1];
                    teachCheck(isset($images[$key]),'圖片清單不完整');
                    if(!isset($imageMap[$key])){
                        $asset=$images[$key];
                        $file=realpath($root.'/'.$asset['path']);
                        teachCheck($file && str_starts_with($file,$root.'/p/'),'圖片路徑不符');
                        $bytes=file_get_contents($file);
                        teachCheck(is_string($bytes) && hash('sha256',$bytes)===$asset['sha256'],'舊圖檔與來源版本不同');
                        $info=@getimagesizefromstring($bytes);
                        teachCheck($info && in_array($info['mime'],['image/jpeg','image/png','image/gif'],true),'不支援的舊圖格式');
                        tq($db,'INSERT INTO teach_image(mime,bytes) VALUES(?,UNHEX(?))',[$info['mime'],bin2hex($bytes)]);
                        $imageMap[$key]=(int)$db->lastInsertId();
                        $saved=tq($db,'SELECT SHA2(bytes,256) FROM teach_image WHERE id=?',[$imageMap[$key]])->fetchColumn();
                        teachCheck($saved===$asset['sha256'],'圖片回讀驗證失敗');
                    }
                    return 'src="/rank/teaching.php?image='.$imageMap[$key].'"';
                },$block['html']);
                teachCheck(!str_contains($block['html'],'/__legacy-teach-image__/'),'圖片未完整對應');
                $count['tables']+=preg_match_all('/<table(?:\s|>)/i',$block['html']);
                tq($db,'INSERT INTO teach_block(article,pos,payload) VALUES(?,?,?)',[$id,$offset,packTeach($block)]);
            }
            foreach($count as $k=>$value){
                teachCheck($value===($item['counts'][$k]??0),'文章內容數量不符：'.$path);
                $totals[$k]+=$value;
            }
            $stored=teachArticle($db,$id);
            teachCheck($stored['title']===$title && (int)$stored['category']===$category && !$stored['visible']
                && count($stored['blocks'])===count($item['blocks']),'後台回讀驗證失敗');
            $inserted[$path]=['id'=>$id,'blocks'=>count($stored['blocks'])];
        }
        teachCheck($categoryCounts==$expected,'分類篇數不符');
        teachCheck(count($inserted)+count($skipped)===32 && teachList($db,false)===$publicBefore,'公開清單不應變更');
        $db->commit();
        return ['inserted'=>$inserted,'skipped'=>$skipped,'verifiedNew'=>$totals,'distinctNewImages'=>count($imageMap),
                'warnings'=>$data['warnings'],'publicBefore'=>count($publicBefore['items'])];
    } catch(Throwable $e) {
        if($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
