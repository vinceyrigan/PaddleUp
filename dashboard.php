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

function sqlEsc($val) {
    return str_replace("'", "''", (string)$val);
}
function h($text) {
    return htmlspecialchars((string)$text);
}

if (!isset($_SESSION['user_id'])) {
    header("Location: login.php?role=player&next=dashboard.php");
    exit;
}

$userid = (int)$_SESSION['user_id'];
$flashError = '';

// ==========================================
// 1. HANDLE POST FORM SUBMISSIONS
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'cancel_rental') {
        $rid = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        if ($rid > 0) {
            sqlsrv_query($conn, "DELETE FROM RENTAL_SLOTS WHERE rental_id = $rid");
            sqlsrv_query($conn, "UPDATE RENTALS SET status = 'Cancelled' WHERE rental_id = $rid AND user_id = $userid");
        }
        header("Location: dashboard.php");
        exit;
    }

    if ($action === 'leave_openplay') {
        $sid = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        if ($sid > 0) {
            sqlsrv_query($conn, "DELETE FROM OPENPLAY_SIGNUPS WHERE session_id = $sid AND user_id = $userid");
        }
        header("Location: dashboard.php");
        exit;
    }

    if ($action === 'profile') {
        $name = trim((string)($_POST['name'] ?? ''));
        $skill = trim((string)($_POST['skill'] ?? ''));
        if ($name === '') {
            $flashError = 'Name cannot be empty.';
        } else {
            $avatarClause = "";
            if (isset($_FILES['avatar']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['avatar']['name'], PATHINFO_EXTENSION));
                $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
                if (in_array($ext, $allowed)) {
                    $dir = 'uploads/avatars/';
                    if (!is_dir($dir)) {
                        mkdir($dir, 0777, true);
                    }
                    $dest = $dir . $userid . '_' . time() . '.' . $ext;
                    if (move_uploaded_file($_FILES['avatar']['tmp_name'], $dest)) {
                        $avatarSql = sqlEsc($dest);
                        $avatarClause = ", avatar = '$avatarSql'";
                    }
                }
            }

            $nameSql = sqlEsc($name);
            $skillSql = sqlEsc($skill);
            $sql = "UPDATE USERS SET fullname = '$nameSql', skill = '$skillSql' $avatarClause WHERE user_id = $userid";
            $res = sqlsrv_query($conn, $sql);
            if ($res === false) {
                $flashError = 'Could not update profile.';
            } else {
                $_SESSION['name'] = $name;
                header("Location: dashboard.php");
                exit;
            }
        }
    }
}

// ==========================================
// 2. LOAD PROFILE, UPCOMING, HISTORY & STATS
// ==========================================
$profile = ['name' => 'Player Name', 'sport' => 'Pickleball', 'skill' => '—', 'pic' => ''];
$uRes = sqlsrv_query($conn, "SELECT fullname, sport, skill, avatar FROM USERS WHERE user_id = $userid");
if ($uRes && ($uRow = sqlsrv_fetch_array($uRes, SQLSRV_FETCH_ASSOC))) {
    $profile['name'] = $uRow['fullname'] ?? 'Player Name';
    $profile['sport'] = !empty($uRow['sport']) ? $uRow['sport'] : 'Pickleball';
    $profile['skill'] = $uRow['skill'] ?? '—';
    $profile['pic'] = $uRow['avatar'] ?? '';
}

$initials = '';
foreach (preg_split('/\s+/', trim($profile['name'])) as $w) {
    if ($w !== '') $initials .= strtoupper($w[0]);
}
$initials = substr($initials ?: 'PN', 0, 2);

$today = date('Y-m-d');
$courts = [];
$opens = [];
$hist = [];

// Court rentals
$rRes = sqlsrv_query($conn, "SELECT r.rental_id, r.receipt_no, r.status, r.hours, r.start_hour, r.courts_label, r.amount_total,
                                    CONVERT(varchar(10), r.play_date, 23) AS iso_date,
                                    v.name AS venue_name, v.city
                             FROM RENTALS r
                             JOIN VENUES v ON v.venue_id = r.venue_id
                             WHERE r.user_id = $userid
                             ORDER BY r.play_date DESC, r.start_hour DESC");
if ($rRes) {
    while ($row = sqlsrv_fetch_array($rRes, SQLSRV_FETCH_ASSOC)) {
        $timeLabel = date('g:i A', mktime((int)$row['start_hour'], 0)) . ' – ' . date('g:i A', mktime((int)$row['start_hour'] + (int)$row['hours'], 0));
        $dateLabel = date('D, M j, Y', strtotime($row['iso_date'])) . ' · ' . $timeLabel;
        $venueLabel = $row['venue_name'] . ', ' . $row['city'];

        if ($row['status'] !== 'Cancelled' && $row['iso_date'] >= $today) {
            $courts[] = [
                'rid' => (int)$row['rental_id'],
                't' => $row['courts_label'],
                'v' => $venueLabel,
                'd' => $dateLabel,
                'iso' => $row['iso_date']
            ];
        }

        $hist[] = [
            'rid' => (int)$row['rental_id'],
            'k' => 'Court rental',
            's' => $row['status'],
            'hrs' => (int)$row['hours'],
            'slots' => 0,
            'd' => date('M j, Y', strtotime($row['iso_date'])),
            't' => $row['courts_label'] . ' (' . $timeLabel . ')',
            'v' => $row['venue_name'],
            'iso' => $row['iso_date'],
            'receipt' => $row['receipt_no'],
            'amount' => $row['amount_total']
        ];
    }
}

// Open play signups
$oRes = sqlsrv_query($conn, "SELECT s.signup_id, s.session_id, s.slots, s.waitlist,
                                    o.title, o.hours, o.fee,
                                    CONVERT(varchar(10), o.play_date, 23) AS iso_date,
                                    CONVERT(varchar(8), o.start_time, 108) AS stime,
                                    v.name AS venue_name, v.city
                             FROM OPENPLAY_SIGNUPS s
                             JOIN OPENPLAY o ON o.session_id = s.session_id
                             JOIN VENUES v ON v.venue_id = o.venue_id
                             WHERE s.user_id = $userid
                             ORDER BY o.play_date DESC, o.start_time DESC");
if ($oRes) {
    while ($orow = sqlsrv_fetch_array($oRes, SQLSRV_FETCH_ASSOC)) {
        $timeLabel = date('g:i A', strtotime($orow['iso_date'] . ' ' . $orow['stime']));
        $dateLabel = date('D, M j, Y', strtotime($orow['iso_date'])) . ' · ' . $timeLabel;
        $venueLabel = $orow['venue_name'] . ', ' . $orow['city'];
        $statusLabel = $orow['waitlist'] ? 'Waitlisted' : 'Joined';

        if (!$orow['waitlist'] && $orow['iso_date'] >= $today) {
            $opens[] = [
                'sid' => (int)$orow['session_id'],
                't' => $orow['title'],
                'v' => $venueLabel,
                'd' => $dateLabel,
                'iso' => $orow['iso_date']
            ];
        }

        $hist[] = [
            'rid' => 0,
            'k' => 'Open play',
            's' => $statusLabel,
            'hrs' => (int)$orow['hours'],
            'slots' => (int)$orow['slots'],
            'd' => date('M j, Y', strtotime($orow['iso_date'])),
            't' => $orow['title'] . ' (' . $timeLabel . ')',
            'v' => $row['venue_name'],
            'iso' => $orow['iso_date'],
            'receipt' => 'OPEN-' . (int)$orow['signup_id'],
            'amount' => (int)$orow['fee'] * (int)$orow['slots']
        ];
    }
}

// Next game
$allUpcoming = [];
foreach ($courts as $c) $allUpcoming[] = ['x' => $c, 'k' => 'Court rental'];
foreach ($opens as $o) $allUpcoming[] = ['x' => $o, 'k' => 'Open play'];
usort($allUpcoming, function ($a, $b) {
    return strcmp($a['x']['iso'], $b['x']['iso']);
});
$nextGame = count($allUpcoming) ? $allUpcoming[0] : null;

// Quick stats
$done = array_filter($hist, function ($item) { return $item['s'] !== 'Cancelled'; });
$stGames = count($done);
$stHours = array_reduce($done, function ($sum, $item) { return $sum + (int)$item['hrs']; }, 0);
$stOpens = count(array_filter($done, function ($item) { return $item['k'] === 'Open play'; }));

// History filters via GET
$filterKind = $_GET['kind'] ?? 'all';
if (!in_array($filterKind, ['all', 'Court rental', 'Open play'])) $filterKind = 'all';

$monthKeys = [];
foreach ($hist as $item) {
    if (!empty($item['iso'])) {
        $ym = substr($item['iso'], 0, 7);
        $monthKeys[$ym] = date('F Y', strtotime($ym . '-01'));
    }
}
krsort($monthKeys);

$filterMonth = $_GET['month'] ?? 'all';
if ($filterMonth !== 'all' && !isset($monthKeys[$filterMonth])) $filterMonth = 'all';

$filteredHist = array_filter($hist, function ($item) use ($filterKind, $filterMonth) {
    if ($filterKind !== 'all' && $item['k'] !== $filterKind) return false;
    if ($filterMonth !== 'all' && substr($item['iso'], 0, 7) !== $filterMonth) return false;
    return true;
});

// Favorite venues
$venueCounts = [];
foreach ($done as $item) {
    if (!empty($item['v'])) $venueCounts[$item['v']] = ($venueCounts[$item['v']] ?? 0) + 1;
}
foreach (array_merge($courts, $opens) as $item) {
    if (!empty($item['v'])) $venueCounts[$item['v']] = ($venueCounts[$item['v']] ?? 0) + 1;
}
arsort($venueCounts);
$topVenues = array_slice($venueCounts, 0, 3, true);

$showModal = (isset($_GET['edit']) && $_GET['edit'] === '1') || ($flashError !== '');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PaddleUp | My Dashboard</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Boldonse&family=League+Spartan:wght@700&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="dashboardstyle.css?v=2">
<style>
  body { background-color: #163521; color: #f3ead9; }
  .reveal { opacity: 1 !important; transform: none !important; }
  a.fbtn, a.hero-btn, a.btn.sm { text-decoration: none; display: inline-block; }
  .log { padding-left: 0; }
</style>
</head>
<body>

<header class="header">
  <img src="images/paddleuplogo.png" alt="PaddleUp" class="logo">
  <nav class="nav">
    <a href="homepage.php">Home</a>
    <a href="courts.php">Courts</a>
    <a href="openplay.php">Open Play</a>
    <a href="overview.php">Dashboard</a>
    <a href="dashboard.php" class="active">Profile</a> <!-- remove class="active" on booking.php -->
  </nav>
</header>

<main class="dashboard">

  <!-- PROFILE -->
  <section class="panel profile" aria-label="Profile">
    <figure class="avatar mb-0">
      <?php if ($profile['pic'] !== '') { ?>
        <img src="<?= h($profile['pic']) ?>" alt="<?= h($profile['name']) ?>">
      <?php } else { ?>
        <?= h($initials) ?>
      <?php } ?>
    </figure>
    <header class="profile-info">
      <p class="eyebrow mb-0">For players</p>
      <h1><?= h($profile['name']) ?></h1>
      <p class="chips mb-0">
        <span class="chip">Preferred sport: <?= h($profile['sport']) ?></span>
        <span class="chip">Skill level: <?= h($profile['skill']) ?></span>
      </p>
    </header>
    <a href="dashboard.php?edit=1" class="hero-btn">Edit profile</a>
  </section>

  <!-- NEXT GAME -->
  <section class="panel next" aria-label="Next game">
    <?php if ($nextGame) { ?>
      <p class="eyebrow mb-0">Next game · <?= h($nextGame['k']) ?></p>
      <h2><?= h($nextGame['x']['t']) ?></h2>
      <p class="next-sub mb-0"><?= h($nextGame['x']['d']) ?><br><?= h($nextGame['x']['v']) ?></p>
    <?php } else { ?>
      <p class="eyebrow mb-0">Next game</p>
      <h2>No upcoming games</h2>
      <p class="next-sub mb-0">Book a court or join an open play to get started.</p>
    <?php } ?>
  </section>

  <!-- QUICK STATS -->
  <section class="stats" aria-label="Quick stats">
    <article class="stat"><strong><?= $stGames ?></strong><span>Games played</span></article>
    <article class="stat"><strong><?= $stHours ?></strong><span>Hours on court</span></article>
    <article class="stat"><strong><?= $stOpens ?></strong><span>Open plays joined</span></article>
  </section>

  <!-- UPCOMING BOOKINGS -->
  <section class="cols">
    <section class="panel reveal" aria-label="Reserved courts">
      <p class="eyebrow mb-0">Upcoming</p>
      <h2>Reserved courts</h2>
      <?php if (count($courts) === 0) { ?>
        <p class="empty">Nothing here yet. Your next game is a few taps away.</p>
        <a href="courts.php" class="hero-btn sm">Find a court</a>
      <?php } else { foreach ($courts as $c) { ?>
        <article class="item">
          <section>
            <strong><?= h($c['t']) ?></strong>
            <p class="mb-0"><?= h($c['v']) ?></p>
            <p class="mb-0"><?= h($c['d']) ?></p>
          </section>
          <span class="item-actions">
            <a class="btn sm" href="booking.php?receipt=<?= (int)$c['rid'] ?>">Receipt</a>
            <form method="post" action="dashboard.php" class="d-inline">
              <input type="hidden" name="action" value="cancel_rental">
              <input type="hidden" name="id" value="<?= (int)$c['rid'] ?>">
              <button type="submit" class="btn sm">Cancel</button>
            </form>
          </span>
        </article>
      <?php } } ?>
    </section>

    <section class="panel reveal" aria-label="Joined open plays">
      <p class="eyebrow mb-0">Upcoming</p>
      <h2>Joined open plays</h2>
      <?php if (count($opens) === 0) { ?>
        <p class="empty">Nothing here yet. Your next game is a few taps away.</p>
        <a href="openplay.php" class="hero-btn sm">Browse open play</a>
      <?php } else { foreach ($opens as $o) { ?>
        <article class="item">
          <section>
            <strong><?= h($o['t']) ?></strong>
            <p class="mb-0"><?= h($o['v']) ?></p>
            <p class="mb-0"><?= h($o['d']) ?></p>
          </section>
          <span class="item-actions">
            <form method="post" action="dashboard.php" class="d-inline">
              <input type="hidden" name="action" value="leave_openplay">
              <input type="hidden" name="id" value="<?= (int)$o['sid'] ?>">
              <button type="submit" class="btn sm">Leave</button>
            </form>
          </span>
        </article>
      <?php } } ?>
    </section>
  </section>

  <!-- HISTORY LOG + FILTER -->
  <section class="panel reveal" aria-label="History">
    <p class="eyebrow mb-0">Past activity</p>
    <h2>History log</h2>
    <form method="get" action="dashboard.php" class="filters">
      <a class="fbtn<?= $filterKind === 'all' ? ' active' : '' ?>" href="dashboard.php?kind=all&month=<?= urlencode($filterMonth) ?>">All</a>
      <a class="fbtn<?= $filterKind === 'Court rental' ? ' active' : '' ?>" href="dashboard.php?kind=Court+rental&month=<?= urlencode($filterMonth) ?>">Court rentals</a>
      <a class="fbtn<?= $filterKind === 'Open play' ? ' active' : '' ?>" href="dashboard.php?kind=Open+play&month=<?= urlencode($filterMonth) ?>">Open play</a>

      <input type="hidden" name="kind" value="<?= h($filterKind) ?>">
      <select name="month" aria-label="Filter by month">
        <option value="all" <?= $filterMonth === 'all' ? 'selected' : '' ?>>All months</option>
        <?php foreach ($monthKeys as $ym => $label) { ?>
          <option value="<?= h($ym) ?>" <?= $filterMonth === $ym ? 'selected' : '' ?>><?= h($label) ?></option>
        <?php } ?>
      </select>
      <button type="submit" class="btn sm">Filter</button>
    </form>

    <ul class="log">
      <?php if (count($filteredHist) === 0) { ?>
        <li class="empty" style="display:block;border:0;min-width:0">No past activity yet.</li>
      <?php } else { foreach ($filteredHist as $hItem) { ?>
        <li>
          <span><?= h($hItem['d']) ?></span>
          <span>
            <?= h($hItem['t']) ?>
            <?php if (!empty($hItem['receipt'])) { ?>
              <small class="receipt">
                <?= h($hItem['receipt']) ?>
                <?php if ($hItem['k'] === 'Open play') { ?>
                  · <?= (int)$hItem['slots'] . ((int)$hItem['slots'] === 1 ? ' slot' : ' slots') ?>
                <?php } ?>
                <?php if ($hItem['amount'] !== null) { ?>
                  · ₱<?= number_format((int)$hItem['amount']) ?>
                <?php } ?>
                <?php if ($hItem['rid'] > 0) { ?>
                  · <a href="booking.php?receipt=<?= (int)$hItem['rid'] ?>">View receipt</a>
                <?php } ?>
              </small>
            <?php } ?>
          </span>
          <span class="tag<?= $hItem['k'] === 'Open play' ? ' o' : '' ?>"><?= h($hItem['k']) ?></span>
        </li>
      <?php } } ?>
    </ul>
  </section>

  <!-- FAVORITE VENUES -->
  <section class="panel reveal" aria-label="Favorite venues">
    <p class="eyebrow mb-0">Most booked</p>
    <h2>Favorite venues</h2>
    <?php if (count($topVenues) === 0) { ?>
      <p class="empty">Play a few games and your favorite venues will show up here.</p>
    <?php } else { $rank = 1; foreach ($topVenues as $vName => $cnt) { ?>
      <article class="item">
        <section><strong><?= $rank++ ?>. <?= h($vName) ?></strong></section>
        <span class="tag o"><?= $cnt . ($cnt === 1 ? ' booking' : ' bookings') ?></span>
      </article>
    <?php } } ?>
  </section>

</main>

<!-- EDIT PROFILE MODAL -->
<?php if ($showModal) { ?>
  <aside class="modal">
    <form class="modal-box" method="post" action="dashboard.php" enctype="multipart/form-data">
      <input type="hidden" name="action" value="profile">
      <h2>Edit profile</h2>
      <?php if ($flashError !== '') { ?>
        <div class="alert alert-danger py-2 px-3 rounded-3 mb-2"><?= h($flashError) ?></div>
      <?php } ?>
      <label for="fName">Name</label>
      <input type="text" id="fName" name="name" value="<?= h($profile['name']) ?>" required>
      <label for="fPic">Profile picture</label>
      <input type="file" id="fPic" name="avatar" accept="image/*">
      <label for="fSkill">Skill level</label>
      <select id="fSkill" name="skill">
        <option value="Beginner" <?= $profile['skill'] === 'Beginner' ? 'selected' : '' ?>>Beginner</option>
        <option value="Intermediate" <?= $profile['skill'] === 'Intermediate' ? 'selected' : '' ?>>Intermediate</option>
        <option value="Advanced" <?= $profile['skill'] === 'Advanced' ? 'selected' : '' ?>>Advanced</option>
      </select>
      <footer class="modal-actions">
        <a href="dashboard.php" class="btn sm">Cancel</a>
        <button type="submit" class="hero-btn sm">Save</button>
      </footer>
    </form>
  </aside>
<?php } ?>

</body>
</html>