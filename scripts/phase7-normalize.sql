-- 先備份與驗證主表資料，再建立讀取檢視表。
CREATE OR REPLACE SQL SECURITY INVOKER VIEW UI_TOURNAMENT_DETAIL AS
SELECT t.tournament_id AS 賽號, e.event_name AS 賽標, t.tournament_name AS 賽名,
       t.start_date AS 開始, t.end_date AS 結束, t.renjunet_tournament_id AS 棋譜,
       t.result_code AS 戰績, e.event_info_html AS 比賽資訊, t.sched_tournament_id AS 戰績表,
       t.rating_level AS 等級, t.venue AS 地點, t.game_rule AS 規則, t.tournament_format AS 賽制, t.event_id
FROM TOURNAMENT t LEFT JOIN TOURNAMENT_EVENT e ON e.event_id=t.event_id;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW UI_DEN_DETAIL AS
SELECT d.序號,d.代號,p.姓名,d.原因,g.grade_name AS 段位,d.段數,d.賽號,d.日期
FROM UI_DEN d JOIN UI_PLAYER p ON p.代號=d.代號 JOIN GRADE g ON g.grade_value=d.段數;

CREATE OR REPLACE SQL SECURITY INVOKER VIEW UI_SUMMARY_DETAIL AS
SELECT s.序號,s.日期,s.賽號,s.代號,p.姓名,s.摘要,s.頭銜
FROM UI_SUMMARY s JOIN UI_PLAYER p ON p.代號=s.代號;

-- 新版網站已切換且逐欄驗證通過後，才可執行下列不可自動回復的 DDL。
CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW UI_TOURNAMENT AS
SELECT tournament_id AS `賽號`, tournament_name AS `賽名`, start_date AS `開始`, end_date AS `結束`, renjunet_tournament_id AS `棋譜`, result_code AS `戰績`, sched_tournament_id AS `戰績表`, rating_level AS `等級`, venue AS `地點`, game_rule AS `規則`, tournament_format AS `賽制`, event_id AS `event_id`
FROM TOURNAMENT;

CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW UI_DEN AS
SELECT den_id AS `序號`, player_id AS `代號`, reason AS `原因`, grade_value AS `段數`, tournament_id AS `賽號`, promotion_date AS `日期`
FROM DEN;

CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW UI_SUMMARY AS
SELECT summary_id AS `序號`, record_date AS `日期`, tournament_id AS `賽號`, player_id AS `代號`, description AS `摘要`, title AS `頭銜`
FROM SUMMARY;

ALTER TABLE TOURNAMENT DROP COLUMN legacy_event_name, DROP COLUMN legacy_event_info_html;

ALTER TABLE DEN DROP COLUMN player_name, DROP COLUMN grade_name;

ALTER TABLE SUMMARY DROP COLUMN player_name;
