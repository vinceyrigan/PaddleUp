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

$today = date('Y-m-d');
$now = date('H:i:s');

$loggedin = isset($_SESSION['user_id']);
$name = $loggedin ? ($_SESSION['name'] ?? 'Player') : '';
$firstName = explode(' ', trim($name))[0] ?: 'Player';
$role = $loggedin ? ($_SESSION['role'] ?? 'player') : '';
$profileHref = ($role === 'manager') ? 'manager.php' : 'dashboard.php';
$profileLabel = ($role === 'manager') ? 'Dashboard' : 'Profile';

// Venues & unique cities
$venues = [];
$venueMap = [];
$cities = [];
$result = sqlsrv_query($conn, "SELECT venue_id, name, city FROM VENUES ORDER BY city, name");
while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
    $vid = (string)$row['venue_id'];
    $venues[] = ['id' => $vid, 'name' => $row['name'], 'city' => $row['city']];
    $venueMap[$vid] = ['name' => $row['name'], 'city' => $row['city']];
    if (!in_array($row['city'], $cities)) {
        $cities[] = $row['city'];
    }
}
sort($cities);

// Next 3 open play sessions
$sql = "SELECT TOP 3 s.session_id, s.title, s.venue_id, s.cap,
               CONVERT(varchar(10), s.play_date, 23) AS d,
               CONVERT(varchar(5), s.start_time, 108) AS tm,
               (SELECT COALESCE(SUM(x.slots), 0) FROM OPENPLAY_SIGNUPS x WHERE x.session_id = s.session_id AND x.waitlist = 0) AS taken
        FROM OPENPLAY s
        WHERE s.play_date > '$today' OR (s.play_date = '$today' AND s.start_time >= '$now')
        ORDER BY s.play_date, s.start_time";
$result = sqlsrv_query($conn, $sql);
if ($result === false) {
    die(print_r(sqlsrv_errors(), true));
}
$sessions = [];
while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
    $sessions[] = $row;
}

// Player's next game
$next = null;
if ($loggedin && $role == 'player') {
    $userid = (int)$_SESSION['user_id'];
    $hour = (int)date('G');

    $rental = null;
    $sql = "SELECT TOP 1 CONVERT(varchar(10), r.play_date, 23) AS d, r.start_hour, r.hours, r.courts_label, v.name AS vname, v.city, v.setting
            FROM RENTALS r JOIN VENUES v ON v.venue_id = r.venue_id
            WHERE r.user_id = $userid AND r.status = 'Confirmed' AND (r.play_date > '$today' OR (r.play_date = '$today' AND r.start_hour + r.hours > $hour))
            ORDER BY r.play_date, r.start_hour";
    $result = sqlsrv_query($conn, $sql);
    $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
    if ($row) {
        $rental = [
            'iso' => $row['d'] . 'T' . sprintf('%02d:00', $row['start_hour']),
            'k' => 'Court rental',
            't' => $row['courts_label'] . ' · ' . $row['setting'],
            'v' => $row['vname'] . ', ' . $row['city'],
            'd' => date('D, M j', strtotime($row['d'])) . ' · ' . date('g:i A', mktime($row['start_hour'], 0)) . ' – ' . date('g:i A', mktime($row['start_hour'] + $row['hours'], 0))
        ];
    }

    $openplay = null;
    $sql = "SELECT TOP 1 CONVERT(varchar(10), s.play_date, 23) AS d, CONVERT(varchar(5), s.start_time, 108) AS tm, s.title, s.cap, v.name AS vname, v.city,
                   (SELECT COALESCE(SUM(x.slots), 0) FROM OPENPLAY_SIGNUPS x WHERE x.session_id = s.session_id AND x.waitlist = 0) AS taken
            FROM OPENPLAY_SIGNUPS g
            JOIN OPENPLAY s ON s.session_id = g.session_id
            JOIN VENUES v ON v.venue_id = s.venue_id
            WHERE g.user_id = $userid AND g.waitlist = 0 AND (s.play_date > '$today' OR (s.play_date = '$today' AND s.start_time >= '$now'))
            ORDER BY s.play_date, s.start_time";
    $result = sqlsrv_query($conn, $sql);
    $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
    if ($row) {
        $openplay = [
            'iso' => $row['d'] . 'T' . $row['tm'],
            'k' => 'Open play',
            't' => $row['title'],
            'v' => $row['vname'] . ', ' . $row['city'],
            'd' => date('D, M j', strtotime($row['d'])) . ' · ' . date('g:i A', strtotime($row['tm'])) . ' · ' . $row['taken'] . '/' . $row['cap'] . ' joined'
        ];
    }

    if ($rental && $openplay) {
        $next = ($rental['iso'] <= $openplay['iso']) ? $rental : $openplay;
    } elseif ($rental) {
        $next = $rental;
    } else {
        $next = $openplay;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>PaddleUp</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Boldonse&family=Poppins:wght@400;600&family=League+Spartan:wght@500;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="homepagestyle.css?v=4">
  <style>.reveal { opacity: 1 !important; transform: none !important; }</style>
</head>
<body>

  <video autoplay muted loop playsinline class="bg-video">
    <source src="images/pickleballbg.mp4" type="video/mp4">
  </video>

  <header class="header">
    <a href="homepage.php" class="logo-link">
      <img src="images/paddleuplogo.png" alt="PaddleUp logo" class="logo">
    </a>

    <nav class="nav">
      <a href="homepage.php" class="nav-link active">Home</a>
      <a href="courts.php" class="nav-link">Courts</a>
      <a href="openplay.php" class="nav-link">Open Play</a>
      <?php if (!$loggedin) { ?>
        <a href="login.php" class="nav-link">Log in</a>
      <?php } else { ?>
        <?php if ($role === 'player') { ?>
          <a href="overview.php" class="nav-link">Dashboard</a>
        <?php } ?>
        <a href="<?= $profileHref ?>" class="nav-link"><?= $profileLabel ?></a>
        <a href="logout.php" class="nav-link">Log out</a>
      <?php } ?>
    </nav>
  </header>

  <main>

    <!-- HERO -->
    <section class="hero">
      <?php if (!$loggedin) { ?>
        <article class="hero-content">
          <h1 class="hero-title">Your court<br> is calling.<br>Pick Up!</h1>
          <p class="hero-quote">From finding a court to joining open play,<br> everything you need to paddle up is right here.</p>
          <footer class="hero-actions">
            <a href="register.php" class="hero-btn">Register now!</a>
            <a href="login.php" class="hero-link">Already have an account?</a>
          </footer>
        </article>
      <?php } else { ?>
        <article class="hero-content">
          <h1 class="hero-title">Welcome back,<br><?= h($firstName) ?>!</h1>
          <p class="hero-quote">Your next game is a few taps away.</p>
          <footer class="hero-actions">
            <a href="courts.php" class="hero-btn">Find a court</a>
            <a href="openplay.php" class="hero-link">Join open play</a>
          </footer>
        </article>
      <?php } ?>
    </section>

    <!-- NEXT GAME (logged-in players) -->
    <?php if ($loggedin && $role === 'player') { ?>
      <section class="band" aria-label="Your next game">
        <h2>Your next game</h2>
        <article class="next-card reveal">
          <?php if ($next) { ?>
            <p class="next-kind"><?= h($next['k']) ?></p>
            <h3><?= h($next['t']) ?></h3>
            <p><?= h($next['d']) ?></p>
            <p><?= h($next['v']) ?></p>
            <a class="next-link" href="dashboard.php">See all in your profile</a>
          <?php } else { ?>
            <h3>No upcoming games</h3>
            <p>Book a court or join an open play to get started.</p>
            <a class="next-link" href="courts.php">Find a court</a>
          <?php } ?>
        </article>
      </section>
    <?php } ?>

    <!-- QUICK COURT SEARCH -->
    <section class="band" aria-label="Find a court">
      <article class="quick-panel reveal">
        <h2>Find a court</h2>
        <p class="band-sub">Pick a city and a date, then see which courts are free.</p>
        <form class="quick-form" action="courts.php" method="get">
          <p>
            <label for="qCity">City</label>
            <select id="qCity" name="city">
              <option value="">All cities</option>
              <?php foreach ($cities as $c) { ?>
                <option value="<?= h($c) ?>"><?= h($c) ?></option>
              <?php } ?>
            </select>
          </p>
          <p>
            <label for="qDate">Date</label>
            <input type="date" id="qDate" name="date" value="<?= h($today) ?>" min="<?= h($today) ?>">
          </p>
          <button type="submit" class="hero-btn">Search courts</button>
        </form>
      </article>
    </section>

    <!-- OPEN PLAY STARTING SOON -->
    <section class="band" aria-label="Open play starting soon">
      <h2 class="reveal">Open play starting soon</h2>
      <p class="band-sub reveal">Join the queue before the slots fill up.</p>
      <section class="soon-grid">
        <?php if (count($sessions) === 0) { ?>
          <p class="band-sub">No open play is scheduled yet. Check back soon.</p>
        <?php } else { ?>
          <?php foreach ($sessions as $s) {
            $vid = (string)$s['venue_id'];
            $v = $venueMap[$vid] ?? ['name' => '', 'city' => ''];
            $left = (int)$s['cap'] - (int)$s['taken'];
            $prettyDate = date('D, M j', strtotime($s['d']));
            $prettyTime = date('g:i A', strtotime($s['tm']));
          ?>
            <article class="soon-card reveal">
              <h3><?= h($s['title']) ?></h3>
              <p class="soon-meta"><?= h($v['name']) ?>, <?= h($v['city']) ?></p>
              <p class="soon-meta"><?= h($prettyDate) ?> at <?= h($prettyTime) ?></p>
              <p class="soon-left"><?= $left > 0 ? ($left . ($left === 1 ? ' slot left' : ' slots left')) : 'Full, waitlist open' ?></p>
              <a class="soon-link" href="openplay.php">View session</a>
            </article>
          <?php } ?>
        <?php } ?>
      </section>
    </section>

    <!-- HOW IT WORKS (guests) -->
    <?php if (!$loggedin) { ?>
      <section class="band" aria-label="How it works">
        <h2 class="reveal">How it works</h2>
        <ol class="steps">
          <li class="step reveal">
            <h3>Find a court or a session</h3>
            <p>Search venues across Cavite by city, setting or name, then pick a date and time that is free.</p>
          </li>
          <li class="step reveal">
            <h3>Log in and reserve</h3>
            <p>Create a free account, choose your court or your open play slots, and confirm.</p>
          </li>
          <li class="step reveal">
            <h3>Show up and play</h3>
            <p>Your bookings and your spot in the queue are saved in your profile.</p>
          </li>
        </ol>
      </section>
    <?php } ?>

  </main>

  <footer class="site-footer">
    <p class="foot-note">PaddleUp. Court rentals and open play across Cavite.</p>
    <nav class="foot-nav" aria-label="Footer">
      <a href="courts.php">Courts</a>
      <a href="openplay.php">Open Play</a>
      <?php if (!$loggedin) { ?>
        <a href="login.php">Log in</a>
        <a href="register.php">Register</a>
        <a href="register.php?role=manager">Run a venue? Register it</a>
      <?php } else { ?>
        <a href="<?= $profileHref ?>"><?= $profileLabel ?></a>
        <a href="logout.php">Log out</a>
      <?php } ?>
    </nav>
  </footer>

</body>
</html>