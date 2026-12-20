<!DOCTYPE HTML>

<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<link href="../../renju.css?v=20261109buttons1" rel="stylesheet" type="text/css">
	<link href="../rank/swiss.css?v=20261109buttons1" rel="stylesheet" type="text/css">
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

<body class="tourb-body">
	<div id="myDiv"></div>
	<main class="tourb-page">

	<?php
	if (isset($_GET['TOUR'])) {
		$TT = $_GET['TOUR'];
	} else {
		$TT = 1;
	}

	require_once 'login.php';
	require_once dirname(__DIR__) . '/rank/swiss-table-render.php';
	require_once dirname(__DIR__) . '/rank/swiss-group.php';

	// 同一頁的組別、對局與段級使用同一份快照，避免改號時讀到不同場次。
	$MYSQL->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
	$MYSQL->beginTransaction();
	$statement = $MYSQL->prepare("SELECT E.event_id,E.賽標,T.戰績,E.比賽資訊
        FROM UI_TOURNAMENT T JOIN UI_TOURNAMENT_EVENT E ON E.event_id=T.event_id WHERE T.賽號=?");
	$statement->execute([$TT]);
	$R = $statement->fetchAll();

	if (!$R) {
		$MYSQL->commit();
		echo '<p>找不到比賽。</p>';
		return;
	}
	echo "<H2>" . htmlspecialchars($R[0]['賽標'], ENT_QUOTES, 'UTF-8') . "</H2>";

	$statement = $MYSQL->prepare("SELECT TT.賽號,TT.開始,TT.結束,TT.賽名,TT.賽標,COUNT(R.player_id)'人數',TT.局數,TT.棋譜,TT.戰績表
FROM (SELECT T.賽號,T.賽名,T.賽標,T.開始,T.結束,T.棋譜,COUNT(G.比賽)'局數',T.戰績表
FROM `UI_TOURNAMENT` `T`
LEFT OUTER JOIN `UI_GAME` `G`
ON T.賽號=G.比賽 AND G.P1>0
WHERE T.event_id=?
GROUP BY T.賽號,T.賽名,T.賽標,T.開始,T.結束,T.棋譜,T.戰績表) `TT`
LEFT OUTER JOIN TOURNAMENT_ENTRY `R`
ON TT.賽號=R.tournament_id
GROUP BY TT.賽號,TT.開始,TT.結束,TT.賽名,TT.賽標,TT.局數,TT.棋譜,TT.戰績表
ORDER BY TT.賽號 ASC");
	$statement->execute([$R[0]['event_id']]);

	echo "<div class='tourb-scroll'>";
	echo "<TABLE class='rank'>";
	echo "<TR><TH>賽號</TH><TH>開始</TH><TH>結束</TH><TH>比賽組別</TH><TH>人數</TH><TH>局數</TH><TH>棋譜</TH><TH>戰績表</TH></TR>";

	$DATA = "";
	foreach ($statement as $row) {
		if ($row['棋譜'] > 0) {
			$PU = "<a target='_blank' href='https://www.renju.net/tournament/" . $row['棋譜'] . "/game'>棋譜</a>";
		} else {
			$PU = "";
		}

		if ($row['戰績表'] > 0) {
			$TTLink = "<a target='_blank' href='https://587.renju.org.tw/Sched/game.html?id=" . $row['戰績表'] . "'>戰績表</a>";
		} else {
			$TTLink = "";
		}

		$DATA = $DATA . "<TR><TD>" . $row['賽號'] . "</TD><TD>" . $row['開始'] . "</TD><TD>" . $row['結束'] . "</TD><TD><a href='tour.php?TOUR=" . $row['賽號'] . "'>" . $row['賽名'] . "</a></TD><TD>" . $row['人數'] . "</TD><TD>" . $row['局數'] . "</TD><TD>" . $PU . "</TD><TD>" . $TTLink . "</TD></TR>";
	}
	$DATA = $DATA . "</TABLE>";
	echo $DATA;
	echo "</div>";

	require_once __DIR__ . '/tournament-result.php';
	try {
		$html = $R[0]['比賽資訊'] ?? null;
		if (trim((string)$html) === '') {
			$code = tournamentResultCode($R[0]['戰績'] ?? null);
			$html = $code !== null ? tournamentResultHtml($MYSQL, $code) : null;
		}
		if (trim((string)$html) !== '') {
			echo "<div class='tourb-legacy'>" . $html . "</div>";
		}
	} catch (Exception $e) {
		error_log('tourb 戰績 ' . $TT . ' ' . $e->getMessage());
		echo '<div class="swiss-empty">歷史戰績讀取失敗。</div>';
	}

	// tourb.php?TOUR=賽號只用來定位賽事。一般賽制同賽事逐場顯示；挑戰賽則依賽標合併成一個區塊。
	echo '<div class="tourb-swiss">';
	try {
		$label = trim((string)($R[0]['賽標'] ?? ''));
		if ($label === '') {
			$swissTours = [(int)$TT];
		} else {
			$swissTourStmt = $MYSQL->prepare('SELECT `賽號` FROM `UI_TOURNAMENT` WHERE event_id=? ORDER BY `賽號` ASC');
			$swissTourStmt->execute([$R[0]['event_id']]);
			$swissTours = array_map('intval', $swissTourStmt->fetchAll(PDO::FETCH_COLUMN));
		}

		$swissGroupData = [];
		foreach ($swissTours as $swissTour) {
			try {
				$swissGroupData[] = swissBuildTournamentData($MYSQL, $swissTour);
			} catch (Throwable $e) {
				$swissGroupData[] = ['error' => $e->getMessage(), 'tour' => $swissTour];
			}
		}

		[$visibleSwissData] = swissVisibleGroupData($swissGroupData, $label);

		foreach ($visibleSwissData as $swissData) {
			if (isset($swissData['error'])) {
				echo '<div class="swiss-empty">賽號 ' . (int)($swissData['tour'] ?? 0) . ' 戰績表讀取失敗。</div>';
				continue;
			}

			$swissData = swissPrepareTournamentRenderData($MYSQL, $swissData);
			echo swissRenderTournamentData($swissData, [
				'admin' => false,
				'show_title' => true,
				'show_meta' => true,
				'show_section_headings' => true,
				'player_prefix' => '',
				'include_history' => false,
				'include_promotions' => true,
				'promotion_heading' => '段級',
				'title_override' => (string)($swissData['_title_override'] ?? ''),
			]);
		}
	} catch (Throwable $e) {
		echo '<div class="swiss-empty">戰績表讀取失敗。</div>';
	}
	$MYSQL->commit();
	echo '</div>';
	?>
	</main>
	<script src="../rank/swiss-ui.js?v=20260901c"></script>
</body>