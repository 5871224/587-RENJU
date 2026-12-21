<!DOCTYPE HTML>

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">

  <link href="js/jquery-ui.min.css" rel="stylesheet">
  <link href="../../renju.css?v=20261109buttons1" rel="stylesheet" type="text/css">

  <script src="/js/jquery-3.7.1.min.js"></script>
  <script src="js/jquery-ui.min.js"></script>
  <script type="text/javascript">
    $(document).ready(function() {
      htmlobj = $.ajax({
        url: "/menu.html",
        async: false
      });
      $("#myDiv").html(htmlobj.responseText);
    });
  </script>

  <script>
    $(function() {
      $("#datepicker").datepicker({
        changeMonth: true,
        changeYear: true,
        yearRange: '1998:',
        dateFormat: 'yy-mm-dd',
        onSelect: function(dateText, inst) {
          window.location.href = "rank.php?DATE=" + dateText;
        }

      });
    });
  </script>
</head>

<body class="ranking-page">
  <div id="myDiv"></div>

  <?php

  require_once 'login.php';
  require_once __DIR__ . '/rating-display.php';
  require_once __DIR__ . '/rank-queries.php';

  [$active, $short, $inactive] = rankingRows($MYSQL, $YY, $Y5);

  echo "<H2 class='rank-heading'>台灣排名 <input type='button' id='datepicker' value='" . $YY . "' aria-label='選擇排名日期'></H2><a href='rankrule.php'>計算方式</a><BR />";
  echo "<TABLE class='rank'><colgroup><col width='50'><col width='100'><col width='60'><col width='50'><col width='50'><col width='50'><col width='60'><col width='80'></colgroup>";
  echo "<TR><TH>排名</TH><TH>棋士</TH><TH>績分</TH><TH>勝</TH><TH>和</TH><TH>負</TH><TH>局數</TH><TH>段級</TH></TR>";
  $S = 1;
  foreach ($active as $row) {
    echo "<TR><TD>" . $S . "</TD><TD><a href='player.php?PLAYER=" . $row['代號'] . "'>" . $row['姓名'] . "</a></TD>" . ratingCell($row['績分']) . "<TD>" . $row['勝'] . "</TD><TD>" . $row['和'] . "</TD><TD>" . $row['負'] . "</TD><TD>" . $row['對局數'] . "</TD><TD>" . $row['段位'] . "</TD></TR>";
    $S += 1;
  }
  echo "</TABLE>";

  echo "<BR/><H2>對局數未滿15局</H2>";
  echo "<TABLE class='rank'><colgroup><col width='100'><col width='60'><col width='50'><col width='50'><col width='50'><col width='60'><col width='80'></colgroup>";
  echo "<TR><TH>棋士</TH><TH>績分</TH><TH>勝</TH><TH>和</TH><TH>負</TH><TH>局數</TH><TH>段級</TH></TR>";
  foreach ($short as $row) {
    echo "<TR><TD><a href='player.php?PLAYER=" . $row['代號'] . "'>" . $row['姓名'] . "</a></TD>" . ratingCell($row['績分']) . "<TD>" . $row['勝'] . "</TD><TD>" . $row['和'] . "</TD><TD>" . $row['負'] . "</TD><TD>" . $row['對局數'] . "</TD><TD>" . $row['段位'] . "</TD></TR>";
  }
  echo "</TABLE>";

  echo "<BR/><H2>五年未參賽棋士</H2>";
  echo "<TABLE class='rank'><colgroup><col width='100'><col width='60'><col width='50'><col width='50'><col width='50'><col width='60'><col width='80'></colgroup>";
  echo "<TR><TH>棋士</TH><TH>績分</TH><TH>勝</TH><TH>和</TH><TH>負</TH><TH>局數</TH><TH>段級</TH></TR>";
  foreach ($inactive as $row) {
    echo "<TR><TD><a href='player.php?PLAYER=" . $row['代號'] . "'>" . $row['姓名'] . "</a></TD>" . ratingCell($row['績分']) . "<TD>" . $row['勝'] . "</TD><TD>" . $row['和'] . "</TD><TD>" . $row['負'] . "</TD><TD>" . $row['對局數'] . "</TD><TD>" . $row['段位'] . "</TD></TR>";
  }
  echo "</TABLE>";

  ?>
</body>