-- MySQL 8，先備份並檢查舊鍵，僅在第 3 階段結構執行一次。
ALTER TABLE GAME DROP PRIMARY KEY, MODIFY player1_id INT NULL,
 ADD game_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 ADD game_type VARCHAR(6) GENERATED ALWAYS AS (IF(player1_id IS NULL,'bye','normal')) STORED,
 ADD player1_key INT GENERATED ALWAYS AS (COALESCE(player1_id,0)) STORED,
 ADD UNIQUE KEY uq_game_pair (tournament_id,round_number,player1_key,player2_id);
UPDATE GAME SET player1_id=NULL WHERE player1_id=0 AND remarks='輪空';
ALTER TABLE GAME ADD CHECK (player2_id>0 AND ((player1_id IS NULL AND COALESCE(remarks,'')='輪空') OR (player1_id IS NOT NULL AND player1_id>0 AND COALESCE(remarks,'')<>'輪空')));
CREATE OR REPLACE ALGORITHM=MERGE SQL SECURITY INVOKER VIEW UI_GAME AS SELECT `tournament_id` AS `比賽`,`round_number` AS `輪次`,`player1_id` AS `P1`,`player2_id` AS `P2`,`player1_score` AS `勝負`,`player1_start_rating` AS `P1分`,`player2_start_rating` AS `P2分`,`remarks` AS `備註`,`renjunet_game_id` AS `棋譜`,`game_id` AS `對局編號`,`game_type` AS `對局類型` FROM GAME;
CREATE OR REPLACE SQL SECURITY INVOKER VIEW TOURNAMENT_ENTRY AS SELECT tournament_id,player1_id player_id FROM GAME WHERE player1_id>0 UNION SELECT tournament_id,player2_id FROM GAME WHERE player2_id>0 UNION SELECT tournament_id,player_id FROM `RANK` WHERE player_id>0;
