# 第 7 階段資料字典與維護手冊

## 資料關聯

```mermaid
erDiagram
    TOURNAMENT_EVENT o|--o{ TOURNAMENT : "所屬賽事"
    TOURNAMENT_RESULT o|..o{ TOURNAMENT : "戰績代碼（無外鍵）"
    TOURNAMENT ||--o{ GAME : "賽號"
    PLAYER o|--o{ GAME : "棋士一"
    PLAYER ||--o{ GAME : "棋士二"
    TOURNAMENT ||--o{ RANK : "賽號"
    PLAYER ||--o{ RANK : "棋士"
    TOURNAMENT o|--o{ DEN : "賽號"
    PLAYER ||--o{ DEN : "棋士"
    GRADE ||--o{ DEN : "段數"
    TOURNAMENT o|--o{ SUMMARY : "賽號"
    PLAYER ||--o{ SUMMARY : "棋士"
    TOURNAMENT ||--o| MEIJIN : "賽號"
    PLAYER o|--o{ MEIJIN : "衛冕者"
    PLAYER o|--o{ MEIJIN : "挑戰者"
    PLAYER ||--o{ MEIJIN : "名人"
    TOURNAMENT o|--o{ SITE_NOTICE : "賽號"
```

- 組別以 event_id 歸屬賽事。任一組可改共用資訊。歷史戰績可以跨賽事共用代碼，不能以代碼推斷賽事。缺少戰績時略過，Swiss 表仍獨立顯示。
- 賽號可以位移。使用後台交易與外鍵連動，舊 TOUR 參數指向當下賽號。列表外的段級、歷程以及首屆名人賽未設定的兩個角色保留 NULL。
- TOURNAMENT_ENTRY 是從對局雙方去重的參賽檢視表。輪空的棋士列在 player2_id。讀取使用 UI_TOURNAMENT_DETAIL、UI_DEN_DETAIL、UI_SUMMARY_DETAIL 與 UI_MEIJIN_DETAIL。寫入使用單表 UI 檢視表，姓名與段級名稱由主表取得。
- 世界資料更新、世界 Elo 重建、台灣績分重建是三個分開的操作。台灣全歷史試算採用使用中的世界 Elo 批次，按各場開賽日前的最後一筆等級分計算。批次或試算版本改變後需重新試算並確認。結構遷移不執行重建。

## 切換與回復

1. 先匯出資料、檢視表、網站版本及原始 HTML，在獨立 MySQL 比對各表欄位值。保留可還原副本。
2. 第 6 階段資料庫先套用 [遷移 SQL](../scripts/phase7-normalize.sql) 前三個檢視表，再部署相容版本 `a616f5c`。確認舊網址回應標頭 X-Renju-Archive 為 sql，內容 SHA-256 與 TOURNAMENT_RESULT 一致。
3. 停止後台異動，核對重複值後套用其餘檢視表和 ALTER。DDL 會自動提交。確認 11 張表與備份一致、公開頁面正常後才移除原檔，保留 game/.htaccess、archive.php 與樣式檔。
4. 程式回退優先部署 `a616f5c`，可沿用新結構。若需完整回復，在隔離資料庫依序匯入備份內各資料表 SQL、views.sql，使用 utf8mb4。比對還原雜湊、外鍵與切換後新增的資料，合併差異才可切換。需要回復靜態網址時，先還原所有原檔並核對，再停用 game 內這條改寫規則。

## 欄位

### PLAYER　棋士

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|player_id|棋士代號|int|否|是|
|player_name|姓名|text|否||
|nickname|暱稱|text|是||
|birth_date|出生日期|date|是||
|gender|性別|int|是||
|rif_id|RIF代號|varchar(6)|是||
|renjunet_player_id|RenjuNet棋士代號|int|是||
|country|國家|text|是||
|is_visible|顯示|int|否||

### TOURNAMENT_EVENT　賽事

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|event_id|賽事代號|int unsigned|否|是|
|event_name|賽事名稱|varchar(255)|否||
|event_info_html|共用比賽資訊HTML|mediumtext|是||

### TOURNAMENT　比賽組別

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|tournament_id|賽號|int|否|是|
|tournament_name|組別名稱|text|否||
|start_date|開始日期|date|否||
|end_date|結束日期|date|否||
|renjunet_tournament_id|RenjuNet賽事代號|varchar(7)|是||
|result_code|歷史戰績代碼|varchar(6)|是||
|sched_tournament_id|Sched戰績表代號|int|是||
|rating_level|績分等級|tinyint(1)|否||
|venue|地點|varchar(255)|是||
|game_rule|規則|varchar(50)|是||
|tournament_format|賽制|varchar(20)|否||
|event_id|所屬賽事|int unsigned|是||

### GAME　對局

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|tournament_id|賽號|int|否||
|round_number|輪次|int|否||
|player1_id|棋士一（輪空為空）|int|是||
|player2_id|棋士二|int|否||
|player1_score|棋士一得分|decimal(4,2)|否||
|player1_start_rating|棋士一起始績分|double|否||
|player2_start_rating|棋士二起始績分|double|否||
|remarks|備註|varchar(20)|是||
|renjunet_game_id|RenjuNet棋譜|varchar(255)|是||
|game_id|對局編號|bigint unsigned|否|是|
|game_type|對局類型（自動）|varchar(6)|是||
|player1_key|棋士一索引鍵（自動）|int|是||

### RANK　排名

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|tournament_id|賽號|int|否|是|
|player_id|棋士代號|int|否|是|
|rating|績分|double|否||
|total_wins|累計勝|int|否||
|total_draws|累計和|int|否||
|total_losses|累計負|int|否||

### DEN　段級

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|den_id|序號|int|否|是|
|player_id|棋士代號|int|否||
|reason|原因|text|否||
|grade_value|段數|int|否||
|tournament_id|賽號|int|是||
|promotion_date|晉升日期|date|否||

### SUMMARY　歷程

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|summary_id|序號|int|否|是|
|record_date|日期|date|是||
|tournament_id|賽號|int|是||
|player_id|棋士代號|int|否||
|description|摘要|text|否||
|title|頭銜|varchar(255)|是||

### MEIJIN　名人

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|tournament_id|賽號|int|否|是|
|defender_player_id|衛冕者|int|是||
|challenger_player_id|挑戰者|int|是||
|meijin_player_id|名人|int|否||

### TOURNAMENT_RESULT　歷史戰績

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|code|六位代碼|char(6)|否|是|
|html|戰績原文HTML|mediumtext|否||

### SITE_NOTICE　公告

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|id|編號|int unsigned|否|是|
|notice_date|日期|date|否||
|type|類別|enum('UPDATE','TOURNAMENT','NEWS')|否||
|title|標題|varchar(255)|否||
|url|連結|varchar(500)|是||
|tournament_id|賽號|int|是||
|is_visible|顯示|tinyint(1)|否||
|is_pinned|置頂|tinyint(1)|否||
|sort_order|排序|int|否||

### GRADE　段級字典

|欄位|意義|型別|允許 NULL|主鍵|
|---|---|---|---|---|
|grade_value|段數|int|否|是|
|grade_name|段級名稱|varchar(3)|否||
