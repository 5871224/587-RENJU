<!DOCTYPE HTML>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link href="../../renju.css" rel="stylesheet" type="text/css">
    <script src="/js/jquery-3.7.1.min.js"></script>
    <script type="text/javascript">
        $(document).ready(function() {
            htmlobj = $.ajax({
                url: "/menu.html",
                async: false
            });
            $("#myDiv").html(htmlobj.responseText);
        });
    </script>
</head>

<body>
    <div id="myDiv"></div>
    <?php

    require_once 'login.php';
    echo "<H1>歷年賽事</H1><a href='games.htm'>比賽介紹</a>　<a target='_blank' href='https://www.facebook.com/pg/renjutw/photos/?ref=page_internal'>比賽剪影</a>";

// 同賽事跨組參賽只計一次，輪空列入參賽人數，不計入實際對局。
    $statement = $MYSQL->query("SELECT
    E.`賽標`,
    MIN(T.`開始`) AS `開始`,
    MIN(T.`結束`) AS `結束`,
    COALESCE(P.`人數`, 0) AS `人數`,
    COALESCE(GC.`局數`, 0) AS `局數`,
    MIN(T.`賽號`) AS `賽號`
FROM `UI_TOURNAMENT` T
JOIN UI_TOURNAMENT_EVENT E ON E.event_id=T.event_id
LEFT JOIN (
    SELECT
        T2.event_id,
        COUNT(DISTINCT GP.player_id) AS `人數`
    FROM `UI_TOURNAMENT` T2
    LEFT JOIN TOURNAMENT_ENTRY GP ON GP.tournament_id = T2.`賽號`
    GROUP BY T2.event_id
) P
    ON P.event_id = T.event_id
LEFT JOIN (
    SELECT
        T3.event_id,
        COUNT(G.`比賽`) AS `局數`
    FROM `UI_TOURNAMENT` T3
    LEFT JOIN `UI_GAME` G
        ON G.`比賽` = T3.`賽號` AND G.P1 > 0
    GROUP BY T3.event_id
) GC
    ON GC.event_id = T.event_id
GROUP BY T.event_id, E.`賽標`, P.`人數`, GC.`局數`
ORDER BY `開始` DESC, `結束` DESC");

    echo "<TABLE class='rank'>";
    echo "<TR><TH>開始日期</TH><TH>賽事</TH><TH>人數</TH><TH>局數</TH></TR>";

    $DATA = "";
    foreach ($statement as $row) {
        if ($row['人數'] == 0) {
            $row['人數'] = "-";
        }
        if ($row['局數'] == 0) {
            $row['局數'] = "-";
        }

        $isInternational = strpos($row['賽標'], "世界") !== false || strpos($row['賽標'], "亞洲") !== false;
        $linkClass = $isInternational ? " class='international-link'" : "";
        $URL = "<a" . $linkClass . " href='tourb.php?TOUR=" . $row['賽號'] . "'>" . htmlspecialchars($row['賽標'], ENT_QUOTES, 'UTF-8') . "</a>";

        $DATA = $DATA . "<TR><TD>" . $row['開始'] . "</TD><TD>" . $URL . "</TD><TD>" . $row['人數'] . "</TD><TD>" . $row['局數'] . "</TD></TR>";
    }
    $DATA = $DATA . "</TABLE><BR/>";
    echo $DATA;
    ?>
</body>