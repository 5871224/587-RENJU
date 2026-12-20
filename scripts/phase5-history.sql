-- MySQL 8。第 4 階段結構完成並備份後執行一次。先核對歷史資料的零值清單。
CREATE TABLE GRADE (grade_value INT NOT NULL PRIMARY KEY,grade_name VARCHAR(3) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL UNIQUE) ENGINE=InnoDB; INSERT INTO GRADE VALUES (-16,'１６級'),(-15,'１５級'),(-14,'１４級'),(-13,'１３級'),(-12,'１２級'),(-11,'１１級'),(-10,'１０級'),(-9,'９級'),(-8,'８級'),(-7,'７級'),(-6,'６級'),(-5,'５級'),(-4,'４級'),(-3,'３級'),(-2,'２級'),(-1,'１級'),(1,'初段'),(2,'二段'),(3,'三段'),(4,'四段'),(5,'五段'),(6,'六段'),(7,'七段'),(8,'八段'),(9,'九段');
CREATE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW UI_DEN_DETAIL AS SELECT d.序號,d.代號,COALESCE(p.姓名,d.姓名) AS 姓名,d.原因,COALESCE(g.grade_name,d.段位) AS 段位,d.段數,NULLIF(d.賽號,0) AS 賽號,d.日期 FROM UI_DEN d LEFT JOIN UI_PLAYER p ON p.代號=d.代號 LEFT JOIN GRADE g ON g.grade_value=d.段數;
CREATE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW UI_SUMMARY_DETAIL AS SELECT s.序號,s.日期,NULLIF(s.賽號,0) AS 賽號,s.代號,COALESCE(p.姓名,s.姓名) AS 姓名,s.摘要,s.頭銜 FROM UI_SUMMARY s LEFT JOIN UI_PLAYER p ON p.代號=s.代號;
CREATE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW UI_MEIJIN_DETAIL AS SELECT m.賽號,NULLIF(m.衛冕者,0) AS 衛冕者,NULLIF(m.挑戰者,0) AS 挑戰者,m.名人,d.姓名 AS 衛冕者姓名,c.姓名 AS 挑戰者姓名,w.姓名 AS 名人姓名,w.生日 AS 名人生日 FROM UI_MEIJIN m LEFT JOIN UI_PLAYER d ON d.代號=NULLIF(m.衛冕者,0) LEFT JOIN UI_PLAYER c ON c.代號=NULLIF(m.挑戰者,0) LEFT JOIN UI_PLAYER w ON w.代號=m.名人;
ALTER TABLE DEN MODIFY tournament_id INT NULL DEFAULT NULL;
UPDATE DEN SET tournament_id=NULL WHERE tournament_id=0 AND den_id IN (1,2,137,282,283,347,348);
UPDATE MEIJIN SET defender_player_id=NULL,challenger_player_id=NULL WHERE tournament_id=19 AND defender_player_id=0 AND challenger_player_id=0 AND meijin_player_id=12;
ALTER TABLE DEN ADD CHECK(tournament_id IS NULL OR tournament_id>0), ADD CHECK(player_id>0), ADD KEY idx_den_tournament(tournament_id);
ALTER TABLE SUMMARY ADD CHECK(tournament_id IS NULL OR tournament_id>0), ADD CHECK(player_id>0);
ALTER TABLE MEIJIN ADD CHECK(tournament_id>0 AND meijin_player_id>0 AND (defender_player_id IS NULL OR defender_player_id>0) AND (challenger_player_id IS NULL OR challenger_player_id>0));
