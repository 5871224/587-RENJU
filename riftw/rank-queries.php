<?php

// 對局先按結束日篩選，輪空與有備註的特殊局不列入。起日不含當天。
function rankingGameTotalsSql(): string
{
    return "SELECT 代號, SUM(分數>1) AS 勝, SUM(分數=1) AS 和, SUM(分數<1) AS 負, COUNT(*) AS 對局數
        FROM (
            SELECT P1 AS 代號, 勝負 AS 分數, 比賽 FROM UI_GAME
            WHERE P1>0 AND P2>0 AND COALESCE(備註,'')=''
            UNION ALL
            SELECT P2, 2-勝負, 比賽 FROM UI_GAME
            WHERE P1>0 AND P2>0 AND COALESCE(備註,'')=''
        ) G JOIN UI_TOURNAMENT T ON T.賽號=G.比賽
        WHERE T.結束>? AND T.結束<=? GROUP BY 代號";
}

function rankingRows(PDO $db, string $date, string $cutoff): array
{
    // 補登的賽號與日期可能倒序。績分沿用賽號順序，活躍資格取最後參賽日。
    $sql = "SELECT P.姓名, ROUND(R.績分,0) AS 績分, P.代號, D.段位,
            COALESCE(S.勝,0) AS 勝, COALESCE(S.和,0) AS 和, COALESCE(S.負,0) AS 負,
            COALESCE(S.對局數,0) AS 對局數, H.最後參賽日
        FROM (
            SELECT A.代號, MAX(A.比賽) AS 最後賽號, MAX(T.結束) AS 最後參賽日
            FROM UI_RANK A JOIN UI_TOURNAMENT T ON T.賽號=A.比賽
            WHERE T.結束<=? GROUP BY A.代號
        ) H
        JOIN UI_RANK R ON R.代號=H.代號 AND R.比賽=H.最後賽號
        JOIN UI_PLAYER P ON P.代號=H.代號 AND P.顯示=1
        LEFT JOIN (" . rankingGameTotalsSql() . ") S ON S.代號=H.代號
        LEFT JOIN (SELECT 代號, MAX(序號) AS 序號 FROM UI_DEN_DETAIL WHERE 日期<=? GROUP BY 代號) B
            ON B.代號=H.代號
        LEFT JOIN UI_DEN_DETAIL D ON D.序號=B.序號
        ORDER BY R.績分 DESC, P.代號";
    $stmt = $db->prepare($sql);
    $stmt->execute([$date, '1000-01-01', $date, $date]);
    $groups = [[], [], []];
    foreach ($stmt as $row) {
        $group = $row['最後參賽日'] <= $cutoff ? 2 : ($row['對局數'] >= 15 ? 0 : 1);
        $groups[$group][] = $row;
    }
    return $groups;
}
