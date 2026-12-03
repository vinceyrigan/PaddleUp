<?php
session_start();

$serverName = "LAPTOP-7T6JPRCH\SQLEXPRESS";
$connectionOptions = [
    "Database" => "PaddleUp",
    "uid" => "",
    "PWD" => "",
    "CharacterSet" => "UTF-8"
];

$conn = sqlsrv_connect($serverName, $connectionOptions);
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}

function h($text) {
    return htmlspecialchars((string)$text);
}
function plural($n, $one, $many) {
    return $n . ' ' . ($n === 1 ? $one : $many);
}
function openplayUrl($params) {
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v !== '' && $v !== null) {
            $clean[$k] = $v;
        }
    }
    return 'openplay.php' . (count($clean) ? '?' . http_build_query($clean) : '');
}

$today = date('Y-m-d');
$now = date('H:i:s');
$MAX_PER_JOIN = 4;

$loggedin = (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] === 'player');
$me = $loggedin ? (int)$_SESSION['user_id'] : null;

$statusMsg = $_SESSION['op_status'] ?? '';
unset($_SESSION['op_status']);

// ==========================================
// 1. HANDLE POST ACTIONS (join, wait, leave)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $sid = (int)($_POST['id'] ?? 0);

    if (!isset($_SESSION['user_id'])) {
        $next = "openplay.php";
        if ($action === 'join') {
            $slots = max(1, min(4, (int)($_POST['slots'] ?? 1)));
            $next = "openplay.php?join=$sid&slots=$slots";
        } elseif ($action === 'wait') {
            $next = "openplay.php?wait=$sid";
        }
        header("Location: login.php?role=player&next=" . urlencode($next));
        exit;
    }

    if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'player') {
        $_SESSION['op_status'] = 'Only players can join open play. Log in with a player account.';
        header("Location: openplay.php");
        exit;
    }

    $userid = (int)$_SESSION['user_id'];
    $res = sqlsrv_query($conn, "SELECT title, cap, CONVERT(varchar(10), play_date, 23) AS d, CONVERT(varchar(8), start_time, 108) AS tm
                                FROM OPENPLAY WHERE session_id = $sid");
    $session = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC);
    if (!$session) {
        $_SESSION['op_status'] = 'Session not found.';
        header("Location: openplay.php");
        exit;
    }

    $title = $session['title'];
    $cap = (int)$session['cap'];
    $msg = '';

    if ($action === 'leave') {
        $how = (string)($_POST['how'] ?? 'all');
        if ($how === 'wait') {
            sqlsrv_query($conn, "DELETE FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND user_id = $userid AND waitlist = 1");
            $msg = "You left the waitlist for $title.";
        } else {
            $resM = sqlsrv_query($conn, "SELECT signup_id, slots FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND user_id = $userid AND waitlist = 0");
            $mine = sqlsrv_fetch_array($resM, SQLSRV_FETCH_ASSOC);
            if (!$mine) {
                $msg = 'You are not in this session.';
            } else {
                $signupId = (int)$mine['signup_id'];
                if ($how === 'all' || (int)$mine['slots'] === 1) {
                    sqlsrv_query($conn, "DELETE FROM OPENPLAY_SIGNUPS WHERE signup_id = $signupId");
                    $msg = "You left $title.";
                } else {
                    sqlsrv_query($conn, "UPDATE OPENPLAY_SIGNUPS SET slots = slots - 1 WHERE signup_id = $signupId");
                    $msg = "You gave up 1 slot in $title.";
                }

                $moved = 0;
                while (true) {
                    $resW = sqlsrv_query($conn, "SELECT TOP 1 signup_id, slots FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND waitlist = 1 ORDER BY created_at, signup_id");
                    $first = sqlsrv_fetch_array($resW, SQLSRV_FETCH_ASSOC);
                    if (!$first) break;

                    $resT = sqlsrv_query($conn, "SELECT COALESCE(SUM(slots), 0) AS taken FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND waitlist = 0");
                    $rowT = sqlsrv_fetch_array($resT, SQLSRV_FETCH_ASSOC);
                    if ($cap - (int)$rowT['taken'] < (int)$first['slots']) break;

                    $promoteId = (int)$first['signup_id'];
                    sqlsrv_query($conn, "UPDATE OPENPLAY_SIGNUPS SET waitlist = 0, created_at = SYSDATETIME() WHERE signup_id = $promoteId");
                    $moved++;
                }
                if ($moved > 0) $msg .= " $moved player(s) moved up from the waitlist.";
            }
        }
    } elseif ($action === 'join' || $action === 'wait') {
        if ($session['d'] < $today || ($session['d'] === $today && $session['tm'] < $now)) {
            $msg = 'This session already started.';
        } else {
            $resDup = sqlsrv_query($conn, "SELECT signup_id FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND user_id = $userid");
            if (sqlsrv_fetch_array($resDup, SQLSRV_FETCH_ASSOC)) {
                $msg = 'You are already signed up for this session.';
            } else {
                $resT = sqlsrv_query($conn, "SELECT COALESCE(SUM(slots), 0) AS taken FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND waitlist = 0");
                $rowT = sqlsrv_fetch_array($resT, SQLSRV_FETCH_ASSOC);
                $left = $cap - (int)$rowT['taken'];

                if ($action === 'join') {
                    $slots = max(1, min(4, (int)($_POST['slots'] ?? 1)));
                    if ($slots > $left) {
                        $msg = "Only $left slot(s) left in $title.";
                    } else {
                        sqlsrv_query($conn, "INSERT INTO OPENPLAY_SIGNUPS (session_id, user_id, slots, waitlist) VALUES ($sid, $userid, $slots, 0)");
                        $msg = "You joined $title with $slots slot(s).";
                    }
                } else {
                    if ($left > 0) {
                        $msg = 'This session still has open slots. Join it instead of the waitlist.';
                    } else {
                        sqlsrv_query($conn, "INSERT INTO OPENPLAY_SIGNUPS (session_id, user_id, slots, waitlist) VALUES ($sid, $userid, 1, 1)");
                        $resP = sqlsrv_query($conn, "SELECT user_id FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND waitlist = 1 ORDER BY created_at, signup_id");
                        $place = 0; $count = 0;
                        while ($rowP = sqlsrv_fetch_array($resP, SQLSRV_FETCH_ASSOC)) {
                            $count++;
                            if ((int)$rowP['user_id'] === $userid) $place = $count;
                        }
                        $msg = "You are #$place on the waitlist for $title.";
                    }
                }
            }
        }
    }

    $_SESSION['op_status'] = $msg;
    header("Location: openplay.php");
    exit;
}

// Resume join/wait after login redirect
if ($loggedin && (isset($_GET['join']) || isset($_GET['wait']))) {
    $sid = isset($_GET['join']) ? (int)$_GET['join'] : (int)$_GET['wait'];
    $isJoin = isset($_GET['join']);
    $res = sqlsrv_query($conn, "SELECT title, cap FROM OPENPLAY WHERE session_id = $sid AND (play_date > '$today' OR (play_date = '$today' AND start_time >= '$now'))");
    $session = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC);
    if ($session) {
        $resDup = sqlsrv_query($conn, "SELECT signup_id FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND user_id = $me");
        if (!sqlsrv_fetch_array($resDup, SQLSRV_FETCH_ASSOC)) {
            $resT = sqlsrv_query($conn, "SELECT COALESCE(SUM(slots), 0) AS taken FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND waitlist = 0");
            $rowT = sqlsrv_fetch_array($resT, SQLSRV_FETCH_ASSOC);
            $left = (int)$session['cap'] - (int)$rowT['taken'];
            if ($isJoin) {
                $slots = max(1, min($MAX_PER_JOIN, (int)($_GET['slots'] ?? 1)));
                if ($slots <= $left) {
                    sqlsrv_query($conn, "INSERT INTO OPENPLAY_SIGNUPS (session_id, user_id, slots, waitlist) VALUES ($sid, $me, $slots, 0)");
                    $_SESSION['op_status'] = "You joined {$session['title']} with $slots slot(s).";
                }
            } elseif ($left <= 0) {
                sqlsrv_query($conn, "INSERT INTO OPENPLAY_SIGNUPS (session_id, user_id, slots, waitlist) VALUES ($sid, $me, 1, 1)");
                $_SESSION['op_status'] = "You joined the waitlist for {$session['title']}.";
            }
        }
    }
    header("Location: openplay.php");
    exit;
}

// ==========================================
// 2. LOAD VENUES, SESSIONS & APPLY FILTERS
// ==========================================
$venueMap = [];
$res = sqlsrv_query($conn, "SELECT venue_id, name, city, setting FROM VENUES ORDER BY city, name");
while ($row = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC)) {
    $venueMap[(string)$row['venue_id']] = $row;
}

$allSessions = [];
$cities = [];
$res = sqlsrv_query($conn, "SELECT session_id, title, venue_id, skill, fee, cap,
                                   CONVERT(varchar(10), play_date, 23) AS d,
                                   CONVERT(varchar(5), start_time, 108) AS tm
                            FROM OPENPLAY
                            WHERE play_date > '$today' OR (play_date = '$today' AND start_time >= '$now')
                            ORDER BY play_date, start_time");
while ($row = sqlsrv_fetch_array($res, SQLSRV_FETCH_ASSOC)) {
    $sid = (int)$row['session_id'];
    $vid = (string)$row['venue_id'];
    $v = $venueMap[$vid] ?? ['name' => '', 'city' => '', 'setting' => ''];
    if ($v['city'] !== '' && !in_array($v['city'], $cities)) {
        $cities[] = $v['city'];
    }

    $roster = [];
    $wait = [];
    $taken = 0;
    $mySlots = 0;
    $waitPos = 0;
    $wIdx = 0;

    $resP = sqlsrv_query($conn, "SELECT g.user_id, g.slots, g.waitlist, u.fullname
                                 FROM OPENPLAY_SIGNUPS g JOIN USERS u ON u.user_id = g.user_id
                                 WHERE g.session_id = $sid
                                 ORDER BY g.created_at, g.signup_id");
    while ($p = sqlsrv_fetch_array($resP, SQLSRV_FETCH_ASSOC)) {
        if ($p['waitlist']) {
            $wIdx++;
            $wait[] = $p;
            if ($me !== null && (int)$p['user_id'] === $me) $waitPos = $wIdx;
        } else {
            $roster[] = $p;
            $taken += (int)$p['slots'];
            if ($me !== null && (int)$p['user_id'] === $me) $mySlots = (int)$p['slots'];
        }
    }

    $row['venue_info'] = $v;
    $row['roster'] = $roster;
    $row['wait'] = $wait;
    $row['taken'] = $taken;
    $row['my_slots'] = $mySlots;
    $row['wait_pos'] = $waitPos;
    $allSessions[] = $row;
}
sort($cities);

$q = trim((string)($_GET['q'] ?? ''));
$city = trim((string)($_GET['city'] ?? 'all'));
if ($city === '') $city = 'all';
$setting = trim((string)($_GET['setting'] ?? 'all'));
if ($setting === '') $setting = 'all';
$dateFilter = trim((string)($_GET['date'] ?? ''));
$groupBy = ($_GET['group'] ?? 'date') === 'venue' ? 'venue' : 'date';

$filtered = array_filter($allSessions, function ($s) use ($city, $setting, $dateFilter, $q) {
    $v = $s['venue_info'];
    if ($city !== 'all' && $v['city'] !== $city) return false;
    if ($setting !== 'all' && $v['setting'] !== $setting) return false;
    if ($dateFilter !== '' && $s['d'] !== $dateFilter) return false;
    if ($q !== '' && stripos($s['title'], $q) === false && stripos($v['name'], $q) === false) return false;
    return true;
});

$groups = [];
foreach ($filtered as $s) {
    $key = ($groupBy === 'venue') ? (string)$s['venue_id'] : $s['d'];
    $groups[$key][] = $s;
}
if ($groupBy === 'venue') {
    uksort($groups, function ($a, $b) use ($groups) {
        return strcasecmp($groups[$a][0]['venue_info']['name'], $groups[$b][0]['venue_info']['name']);
    });
}

$baseParams = [
    'q' => $q,
    'city' => $city !== 'all' ? $city : '',
    'setting' => $setting !== 'all' ? $setting : '',
    'date' => $dateFilter,
    'group' => $groupBy !== 'date' ? $groupBy : ''
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PaddleUp | Open Play</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Boldonse&family=League+Spartan:wght@700&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="courtsstyle.css?v=3">
<link rel="stylesheet" href="openplaystyle.css?v=2">
<style>
  body { background-color: #163521; color: #f3ead9; }
  a.fbtn { text-decoration: none; display: inline-block; }
  .roster { padding-left: 0; }
  summary.roster-toggle { list-style: none; }
</style>
</head>
<body>

<header class="header">
  <img src="images/paddleuplogo.png" alt="PaddleUp" class="logo">
  <nav class="nav">
    <a href="homepage.php">Home</a>
    <a href="courts.php" class="active">Courts</a> <!-- move class="active" to Open Play on openplay.php -->
    <a href="openplay.php">Open Play</a>
    <?php if ($loggedin) { ?>
      <a href="overview.php">Dashboard</a>
      <a href="dashboard.php">Profile</a>
    <?php } ?>
  </nav>
</header>

<main class="courts-page">

  <section class="panel" aria-label="Search open play">
    <p class="eyebrow mb-0">Open Play</p>
    <h1>Join the queue</h1>

    <form method="get" action="openplay.php">
      <?php if ($city !== 'all') { ?><input type="hidden" name="city" value="<?= h($city) ?>"><?php } ?>
      <section class="filter-grid four">
        <p class="fld mb-0">
          <label for="q">Session or venue name</label>
          <input type="search" id="q" name="q" value="<?= h($q) ?>" placeholder="e.g. Rim &amp; Rally">
        </p>
        <p class="fld mb-0">
          <label for="setting">Setting</label>
          <select id="setting" name="setting">
            <option value="all" <?= $setting === 'all' ? 'selected' : '' ?>>Indoor and outdoor</option>
            <option <?= $setting === 'Indoor' ? 'selected' : '' ?>>Indoor</option>
            <option <?= $setting === 'Outdoor' ? 'selected' : '' ?>>Outdoor</option>
            <option <?= $setting === 'Semi-outdoor' ? 'selected' : '' ?>>Semi-outdoor</option>
          </select>
        </p>
        <p class="fld mb-0">
          <label for="date">Date</label>
          <input type="date" id="date" name="date" value="<?= h($dateFilter) ?>" min="<?= h($today) ?>">
        </p>
        <p class="fld mb-0">
          <label for="group">Group by</label>
          <select id="group" name="group">
            <option value="date" <?= $groupBy === 'date' ? 'selected' : '' ?>>Date</option>
            <option value="venue" <?= $groupBy === 'venue' ? 'selected' : '' ?>>Venue</option>
          </select>
        </p>
      </section>

      <div class="mt-3 d-flex gap-2">
        <button type="submit" class="btn sm">Apply filters</button>
        <?php if ($q !== '' || $setting !== 'all' || $dateFilter !== '' || $city !== 'all') { ?>
          <a href="openplay.php" class="btn sm" style="text-decoration:none;">Clear</a>
        <?php } ?>
      </div>
    </form>

    <section class="filters" aria-label="Filter by city">
      <a class="fbtn<?= $city === 'all' ? ' active' : '' ?>" href="<?= h(openplayUrl(array_merge($baseParams, ['city' => '']))) ?>">All cities</a>
      <?php foreach ($cities as $c) { ?>
        <a class="fbtn<?= $city === $c ? ' active' : '' ?>" href="<?= h(openplayUrl(array_merge($baseParams, ['city' => $c]))) ?>"><?= h($c) ?></a>
      <?php } ?>
    </section>
  </section>

  <?php if ($statusMsg !== '') { ?>
    <p class="status mb-0" role="status"><?= h($statusMsg) ?></p>
  <?php } ?>

  <p class="result-count mb-0"><?= plural(count($filtered), 'session', 'sessions') ?> found</p>

  <section id="list">
    <?php if (count($filtered) === 0) { ?>
      <p class="empty">No open play matches your search. Try another city or clear the date.</p>
    <?php } else { foreach ($groups as $gKey => $items) {
      $headLabel = ($groupBy === 'venue')
        ? $items[0]['venue_info']['name']
        : (($gKey === $today ? 'Today · ' : '') . date('D, M j', strtotime($gKey)));
    ?>
      <section class="group">
        <h2 class="group-head"><?= h($headLabel) ?><small><?= plural(count($items), 'session', 'sessions') ?></small></h2>
        <section class="venues">
          <?php foreach ($items as $s) {
            $v = $s['venue_info'];
            $used = (int)$s['taken'];
            $cap = (int)$s['cap'];
            $left = $cap - $used;
            $pct = $cap > 0 ? round($used / $cap * 100) : 0;
            $prettyDate = date('D, M j', strtotime($s['d']));
            $prettyTime = date('g:i A', strtotime($s['tm']));
          ?>
            <article class="venue op">
              <h3><?= h($s['title']) ?></h3>
              <p class="v-place mb-0"><?= h($v['name']) ?>, <?= h($v['city']) ?></p>
              <p class="v-when mb-0"><?= h($prettyDate) ?> at <?= h($prettyTime) ?></p>
              <p class="chips">
                <span class="chip"><?= h($v['setting']) ?></span>
                <span class="chip"><?= h($s['skill']) ?></span>
                <span class="chip">₱<?= (int)$s['fee'] ?> per player</span>
              </p>
              <p class="meter<?= $left === 0 ? ' full' : '' ?>"><span style="width:<?= $pct ?>%"></span></p>
              <p class="v-free"><?= $used ?> of <?= $cap ?> slots taken · <?= $left > 0 ? plural($left, 'slot', 'slots') . ' left' : 'full' ?></p>

              <footer class="join-row">
                <?php if ($s['my_slots'] > 0) { ?>
                  <p class="you mb-1">You are in with <?= plural($s['my_slots'], 'slot', 'slots') ?>.</p>
                  <form method="post" action="openplay.php" class="d-inline">
                    <input type="hidden" name="action" value="leave">
                    <input type="hidden" name="id" value="<?= (int)$s['session_id'] ?>">
                    <input type="hidden" name="how" value="all">
                    <button type="submit" class="btn sm">Leave session</button>
                  </form>
                  <?php if ($s['my_slots'] > 1) { ?>
                    <form method="post" action="openplay.php" class="d-inline">
                      <input type="hidden" name="action" value="leave">
                      <input type="hidden" name="id" value="<?= (int)$s['session_id'] ?>">
                      <input type="hidden" name="how" value="one">
                      <button type="submit" class="btn sm">Give up 1 slot</button>
                    </form>
                  <?php } ?>
                <?php } elseif ($s['wait_pos'] > 0) { ?>
                  <p class="you mb-1">You are #<?= $s['wait_pos'] ?> on the waitlist.</p>
                  <form method="post" action="openplay.php" class="d-inline">
                    <input type="hidden" name="action" value="leave">
                    <input type="hidden" name="id" value="<?= (int)$s['session_id'] ?>">
                    <input type="hidden" name="how" value="wait">
                    <button type="submit" class="btn sm">Leave waitlist</button>
                  </form>
                <?php } elseif ($left > 0) { ?>
                  <form method="post" action="openplay.php" class="d-flex align-items-center gap-2">
                    <input type="hidden" name="action" value="join">
                    <input type="hidden" name="id" value="<?= (int)$s['session_id'] ?>">
                    <label for="n<?= (int)$s['session_id'] ?>">Slots</label>
                    <select id="n<?= (int)$s['session_id'] ?>" name="slots">
                      <?php for ($n = 1; $n <= min($left, $MAX_PER_JOIN); $n++) { ?>
                        <option value="<?= $n ?>"><?= $n ?></option>
                      <?php } ?>
                    </select>
                    <button type="submit" class="hero-btn sm"><?= $loggedin ? 'Join' : 'Log in to join' ?></button>
                  </form>
                <?php } else { ?>
                  <p class="full-note mb-1">This session is full. <?= plural(count($s['wait']), 'player is', 'players are') ?> waiting.</p>
                  <form method="post" action="openplay.php">
                    <input type="hidden" name="action" value="wait">
                    <input type="hidden" name="id" value="<?= (int)$s['session_id'] ?>">
                    <button type="submit" class="hero-btn sm"><?= $loggedin ? 'Join waitlist' : 'Log in to join waitlist' ?></button>
                  </form>
                <?php } ?>
              </footer>

              <details class="mt-2">
                <summary class="roster-toggle">Who is in line (<?= count($s['roster']) ?>)</summary>
                <ul class="roster">
                  <?php
                  $pos = 1;
                  foreach ($s['roster'] as $r) {
                    $from = $pos;
                    $pos += (int)$r['slots'];
                    $isMe = ($me !== null && (int)$r['user_id'] === $me);
                  ?>
                    <li<?= $isMe ? ' class="me"' : '' ?>>
                      <span><b class="pos">#<?= $from . ((int)$r['slots'] > 1 ? '–' . ($pos - 1) : '') ?></b> <?= h($isMe ? $r['fullname'] . ' (you)' : $r['fullname']) ?></span>
                      <?php if ((int)$r['slots'] > 1) { ?>
                        <span class="extra">+<?= (int)$r['slots'] - 1 ?> guest<?= (int)$r['slots'] > 2 ? 's' : '' ?></span>
                      <?php } ?>
                    </li>
                  <?php } ?>
                  <?php foreach ($s['wait'] as $wi => $r) {
                    $isMe = ($me !== null && (int)$r['user_id'] === $me);
                  ?>
                    <li class="wait<?= $isMe ? ' me' : '' ?>">
                      <span><b class="pos">W<?= $wi + 1 ?></b> <?= h($isMe ? $r['fullname'] . ' (you)' : $r['fullname']) ?></span>
                      <span class="extra">Waitlist</span>
                    </li>
                  <?php } ?>
                </ul>
              </details>
            </article>
          <?php } ?>
        </section>
      </section>
    <?php } } ?>
  </section>

</main>
</body>
</html>