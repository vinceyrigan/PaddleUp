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

function rateText($min, $max) {
    if ($min === null || $min === '') return 'Rate not listed';
    $fMin = '₱' . number_format((int)$min);
    if ($max !== null && $max !== '' && (int)$max !== (int)$min) {
        return $fMin . '–₱' . number_format((int)$max) . '/hr';
    }
    return $fMin . '/hr';
}

function venueThumb($name, $setting, $uploadedPhoto = '') {
    // 1. Manager-uploaded image stored in VENUES.photo
    if (!empty($uploadedPhoto) && file_exists(__DIR__ . '/' . $uploadedPhoto)) {
        return $uploadedPhoto;
    }

    // 2. Named local images in images/
    $map = [
        'Imus Pickleball Hub'   => 'images/court-imus.jpg',
        'Dasma Rally Club'      => 'images/court-dasma.jpg',
        'Bacoor Smash Arena'    => 'images/court-bacoor.jpg',
        'Tagaytay Ridge Courts' => 'images/court-tagaytay.jpg',
    ];
    if (isset($map[$name]) && file_exists(__DIR__ . '/' . $map[$name])) {
        return $map[$name];
    }

    // 3. High-res fallback photos by court setting
    if ($setting === 'Indoor') {
        return 'https://images.unsplash.com/photo-1626224583764-f87db24ac4ea?auto=format&fit=crop&w=700&q=85';
    }
    if ($setting === 'Semi-outdoor') {
        return 'https://images.unsplash.com/photo-1554068865-24cecd4e34b8?auto=format&fit=crop&w=700&q=85';
    }
    return 'https://images.unsplash.com/photo-1595435934249-5df7ed86e1c0?auto=format&fit=crop&w=700&q=85';
}

// Require player login
if (!isset($_SESSION['user_id'])) {
    header("Location: login.php?role=player&next=overview.php");
    exit;
}

$userid = (int)$_SESSION['user_id'];
$today = date('Y-m-d');
$nowhour = (int)date('G');
$minhour = $nowhour + 1;

// Ensure VENUES.photo column exists
sqlsrv_query($conn, "IF COL_LENGTH('VENUES', 'photo') IS NULL ALTER TABLE VENUES ADD photo NVARCHAR(255) NULL");

// 1. Load Player Profile
$profile = ['name' => 'Player Name', 'sport' => 'Pickleball', 'skill' => 'Beginner', 'pic' => ''];
$uRes = sqlsrv_query($conn, "SELECT fullname, sport, skill, avatar FROM USERS WHERE user_id = $userid");
if ($uRes && ($uRow = sqlsrv_fetch_array($uRes, SQLSRV_FETCH_ASSOC))) {
    $profile['name'] = $uRow['fullname'] ?? 'Player Name';
    $profile['sport'] = !empty($uRow['sport']) ? $uRow['sport'] : 'Pickleball';
    $profile['skill'] = !empty($uRow['skill']) ? $uRow['skill'] : 'Beginner';
    $profile['pic'] = $uRow['avatar'] ?? '';
}

$initials = '';
foreach (preg_split('/\s+/', trim($profile['name'])) as $w) {
    if ($w !== '') $initials .= strtoupper($w[0]);
}
$initials = substr($initials ?: 'PU', 0, 2);

// 2. Load Stats & Recent Activity
$totalGames = 0;
$totalHours = 0;
$totalSpend = 0;
$venueCounts = [];
$recentActivity = [];
$upcomingGames = [];

// Rentals
$rRes = sqlsrv_query($conn, "SELECT r.rental_id, r.receipt_no, r.status, r.hours, r.start_hour, r.courts_label, r.amount_total,
                                    CONVERT(varchar(10), r.play_date, 23) AS iso_date,
                                    v.name AS venue_name, v.city, v.setting
                             FROM RENTALS r
                             JOIN VENUES v ON v.venue_id = r.venue_id
                             WHERE r.user_id = $userid
                             ORDER BY r.play_date DESC, r.start_hour DESC");
if ($rRes) {
    while ($row = sqlsrv_fetch_array($rRes, SQLSRV_FETCH_ASSOC)) {
        $timeLabel = date('g:i A', mktime((int)$row['start_hour'], 0)) . ' – ' . date('g:i A', mktime((int)$row['start_hour'] + (int)$row['hours'], 0));
        if ($row['status'] !== 'Cancelled') {
            $totalGames++;
            $totalHours += (int)$row['hours'];
            if ($row['amount_total'] !== null) {
                $totalSpend += (int)$row['amount_total'];
            }
            $venueCounts[$row['venue_name']] = ($venueCounts[$row['venue_name']] ?? 0) + 1;

            if ($row['iso_date'] >= $today) {
                $upcomingGames[] = [
                    'iso' => $row['iso_date'] . ' ' . sprintf('%02d:00', $row['start_hour']),
                    'kind' => 'Court Rental',
                    'title' => $row['courts_label'],
                    'venue' => $row['venue_name'],
                    'city' => $row['city'],
                    'setting' => $row['setting'],
                    'date_str' => date('D, M j', strtotime($row['iso_date'])),
                    'time_str' => $timeLabel,
                    'link' => 'booking.php?receipt=' . (int)$row['rental_id']
                ];
            }
        }
        $recentActivity[] = [
            'iso' => $row['iso_date'],
            'title' => $row['courts_label'] . ' · ' . $row['venue_name'],
            'sub' => date('M j', strtotime($row['iso_date'])) . ' · ' . $row['status'],
            'badge' => $row['receipt_no'] ?: ('#' . $row['rental_id']),
            'link' => 'booking.php?receipt=' . (int)$row['rental_id']
        ];
    }
}

// Open Play
$oRes = sqlsrv_query($conn, "SELECT s.signup_id, s.session_id, s.slots, s.waitlist,
                                    o.title, o.hours, o.fee,
                                    CONVERT(varchar(10), o.play_date, 23) AS iso_date,
                                    CONVERT(varchar(5), o.start_time, 108) AS stime,
                                    v.name AS venue_name, v.city, v.setting
                             FROM OPENPLAY_SIGNUPS s
                             JOIN OPENPLAY o ON o.session_id = s.session_id
                             JOIN VENUES v ON v.venue_id = o.venue_id
                             WHERE s.user_id = $userid
                             ORDER BY o.play_date DESC, o.start_time DESC");
if ($oRes) {
    while ($orow = sqlsrv_fetch_array($oRes, SQLSRV_FETCH_ASSOC)) {
        $totalGames++;
        $totalHours += (int)$orow['hours'];
        $totalSpend += (int)$orow['fee'] * (int)$orow['slots'];
        $venueCounts[$orow['venue_name']] = ($venueCounts[$orow['venue_name']] ?? 0) + 1;
        $tStr = date('g:i A', strtotime($orow['stime']));

        if (!$orow['waitlist'] && $orow['iso_date'] >= $today) {
            $upcomingGames[] = [
                'iso' => $orow['iso_date'] . ' ' . $orow['stime'],
                'kind' => 'Open Play',
                'title' => $orow['title'],
                'venue' => $orow['venue_name'],
                'city' => $orow['city'],
                'setting' => $orow['setting'],
                'date_str' => date('D, M j', strtotime($orow['iso_date'])),
                'time_str' => $tStr,
                'link' => 'openplay.php'
            ];
        }
        $recentActivity[] = [
            'iso' => $orow['iso_date'],
            'title' => $orow['title'] . ' · ' . $orow['venue_name'],
            'sub' => date('M j', strtotime($orow['iso_date'])) . ' · ' . ($orow['waitlist'] ? 'Waitlisted' : 'Joined'),
            'badge' => (int)$orow['slots'] . ' slot' . ((int)$orow['slots'] > 1 ? 's' : ''),
            'link' => 'openplay.php'
        ];
    }
}

usort($upcomingGames, function ($a, $b) {
    return strcmp($a['iso'], $b['iso']);
});
$featuredMatch = count($upcomingGames) > 0 ? $upcomingGames[0] : null;

usort($recentActivity, function ($a, $b) {
    return strcmp($b['iso'], $a['iso']);
});
$recentActivity = array_slice($recentActivity, 0, 4);

arsort($venueCounts);
$favVenues = array_slice($venueCounts, 0, 3, true);

// 3. Load Existing Courts / Venues List (with City, Setting, and Availability Filters)
$q = trim((string)($_GET['q'] ?? ''));
$cityFilter = trim((string)($_GET['city'] ?? 'all'));
if ($cityFilter === '') $cityFilter = 'all';

$settingFilter = trim((string)($_GET['setting'] ?? 'all'));
if (!in_array($settingFilter, ['all', 'Indoor', 'Outdoor', 'Semi-outdoor'])) {
    $settingFilter = 'all';
}
$availOnly = (isset($_GET['avail']) && $_GET['avail'] === '1');

$vSql = "SELECT v.venue_id, v.name, v.city, v.setting, v.rate_min, v.rate_max, v.photo,
                (SELECT COUNT(*) FROM COURTS c WHERE c.venue_id = v.venue_id) AS courts,
                (SELECT COUNT(*)
                 FROM COURTS c
                 CROSS JOIN (VALUES (6),(7),(8),(9),(10),(11),(12),(13),(14),(15),(16),(17),(18),(19),(20),(21)) AS H(h)
                 WHERE c.venue_id = v.venue_id
                   AND H.h >= $minhour
                   AND NOT EXISTS (SELECT 1 FROM RENTAL_SLOTS s
                                   WHERE s.court_id = c.court_id AND s.play_date = '$today' AND s.start_hour = H.h)
                   AND NOT EXISTS (SELECT 1 FROM BLOCKED_HOURS b
                                   WHERE b.venue_id = c.venue_id AND (b.court_id IS NULL OR b.court_id = c.court_id)
                                     AND b.block_date = '$today' AND H.h >= b.start_hour AND H.h < b.end_hour)
                ) AS free_slots
         FROM VENUES v
         ORDER BY v.city, v.name";
$vRes = sqlsrv_query($conn, $vSql);
$allVenues = [];
$availableCities = [];
if ($vRes) {
    while ($vRow = sqlsrv_fetch_array($vRes, SQLSRV_FETCH_ASSOC)) {
        if (!in_array($vRow['city'], $availableCities)) {
            $availableCities[] = $vRow['city'];
        }
        if ($cityFilter !== 'all' && $vRow['city'] !== $cityFilter) continue;
        if ($settingFilter !== 'all' && $vRow['setting'] !== $settingFilter) continue;
        if ($availOnly && (int)$vRow['free_slots'] <= 0) continue;
        if ($q !== '' && stripos($vRow['name'], $q) === false && stripos($vRow['city'], $q) === false) continue;
        $allVenues[] = $vRow;
    }
}
sort($availableCities);

$venuesByCity = [];
foreach ($allVenues as $v) {
    $venuesByCity[$v['city']][] = $v;
}

// 4. Active Players Community Avatars (Right Sidebar)
$communityPlayers = [];
$pRes = sqlsrv_query($conn, "SELECT TOP 10 user_id, fullname, avatar FROM USERS WHERE role = 'player' AND user_id <> $userid ORDER BY user_id DESC");
if ($pRes) {
    while ($pRow = sqlsrv_fetch_array($pRes, SQLSRV_FETCH_ASSOC)) {
        $pInit = '';
        foreach (preg_split('/\s+/', trim($pRow['fullname'])) as $pw) {
            if ($pw !== '') $pInit .= strtoupper($pw[0]);
        }
        $pRow['initials'] = substr($pInit ?: 'PL', 0, 2);
        $communityPlayers[] = $pRow;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PaddleUp | Dashboard Overview</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Boldonse&family=League+Spartan:wght@600;700;800&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="overviewstyle.css?v=5">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
</head>
<body>

<header class="header">
  <a href="homepage.php" class="logo-link">
    <img src="images/paddleuplogo.png" alt="PaddleUp logo" class="logo">
  </a>

  <nav class="nav">
    <a href="homepage.php">Home</a>
    <a href="courts.php">Courts</a>
    <a href="openplay.php">Open Play</a>
    <a href="overview.php" class="active">Dashboard</a>
    <a href="dashboard.php">Profile</a>
    <a href="logout.php">Log out</a>
  </nav>
</header>

<div class="app-shell">

  <!-- ==========================================
       LEFT SIDEBAR: PROFILE + NAV + FAVORITES
       ========================================== -->
  <aside class="sidebar-left">

    <!-- Profile Summary Card -->
    <section class="side-profile">
      <div class="avatar-ring">
        <div class="side-avatar">
          <?php if ($profile['pic'] !== '') { ?>
            <img src="<?= h($profile['pic']) ?>" alt="<?= h($profile['name']) ?>">
          <?php } else { ?>
            <?= h($initials) ?>
          <?php } ?>
        </div>
      </div>
      <h2 class="side-name"><?= h($profile['name']) ?></h2>
      <p class="side-role"><?= h($profile['sport']) ?> · <span><?= h($profile['skill']) ?></span></p>

      <div class="side-mini-stats">
        <div>
          <strong><?= $totalGames ?></strong>
          <span>Games</span>
        </div>
        <div>
          <strong><?= $totalHours ?>h</strong>
          <span>On Court</span>
        </div>
      </div>
    </section>

    <!-- Navigation Menu -->
    <nav class="side-nav" aria-label="Dashboard menu">
      <a href="overview.php" class="side-link active">
        <span class="nav-dot"></span> Dashboard
      </a>
      <a href="dashboard.php" class="side-link">
        <span class="nav-dot"></span> My Profile
      </a>
      <a href="courts.php" class="side-link">
        <span class="nav-dot"></span> Book Courts
      </a>
      <a href="openplay.php" class="side-link">
        <span class="nav-dot"></span> Open Play
      </a>
      <a href="logout.php" class="side-link">
        <span class="nav-dot"></span> Log out
      </a>
    </nav>

    <!-- Favourite Venues -->
    <section class="side-group">
      <div class="side-group-head">
        <h3>Favourite Venues</h3>
        <a href="courts.php" class="mini-plus" title="Explore venues">+</a>
      </div>
      <?php if (count($favVenues) === 0) { ?>
        <p class="side-muted">Book a court to build your favourites list.</p>
      <?php } else { ?>
        <ul class="fav-list">
          <?php foreach ($favVenues as $vName => $count) { ?>
            <li>
              <span class="fav-badge"><?= strtoupper(substr($vName, 0, 1)) ?></span>
              <span class="fav-title"><?= h($vName) ?></span>
              <small><?= $count ?>x</small>
            </li>
          <?php } ?>
        </ul>
      <?php } ?>
    </section>
  </aside>

  <!-- ==========================================
       CENTER MAIN FEED: SEARCH + HERO + COURTS
       ========================================== -->
  <main class="center-feed">

    <!-- Top Search & City Filter Bar -->
    <header class="topbar">
      <form method="get" action="overview.php" class="search-box">
        <?php if ($settingFilter !== 'all') { ?>
          <input type="hidden" name="setting" value="<?= h($settingFilter) ?>">
        <?php } ?>
        <?php if ($availOnly) { ?>
          <input type="hidden" name="avail" value="1">
        <?php } ?>

        <input type="search" name="q" value="<?= h($q) ?>" placeholder="Search court or venue name...">

        <select name="city" aria-label="Filter by city" class="city-select">
          <option value="all" <?= $cityFilter === 'all' ? 'selected' : '' ?>>All Cities</option>
          <?php foreach ($availableCities as $cName) { ?>
            <option value="<?= h($cName) ?>" <?= $cityFilter === $cName ? 'selected' : '' ?>><?= h($cName) ?></option>
          <?php } ?>
        </select>

        <button type="submit" aria-label="Filter">Filter</button>
      </form>

      <div class="topbar-actions">
        <a href="courts.php" class="btn-orange-pill">+ Book a Court</a>
      </div>
    </header>

    <!-- Featured Hero Card -->
    <section class="hero-banner">
      <div class="hero-banner-top">
        <span class="live-pill">
          <?= $featuredMatch ? h($featuredMatch['kind']) : 'Ready to Rally' ?>
        </span>
        <span class="banner-date">
          <?= $featuredMatch ? h($featuredMatch['date_str'] . ' · ' . $featuredMatch['time_str']) : date('D, M j, Y') ?>
        </span>
      </div>

      <?php if ($featuredMatch) { ?>
        <div class="hero-banner-main">
          <div>
            <p class="banner-sub"><?= h($featuredMatch['city']) ?>, Cavite · <?= h($featuredMatch['setting']) ?></p>
            <h1><?= h($featuredMatch['venue']) ?></h1>
            <p class="banner-court"><?= h($featuredMatch['title']) ?></p>
          </div>
          <a href="<?= h($featuredMatch['link']) ?>" class="banner-cta">View Details &rarr;</a>
        </div>
      <?php } else { ?>
        <div class="hero-banner-main">
          <div>
            <p class="banner-sub">Cavite Pickleball Network</p>
            <h1>Your Next Court Awaits</h1>
            <p class="banner-court">Browse <?= count($allVenues) ?> available <?= count($allVenues) === 1 ? 'venue' : 'venues' ?> or join today's open play queue.</p>
          </div>
          <a href="courts.php" class="banner-cta">Find a Court &rarr;</a>
        </div>
      <?php } ?>
    </section>

    <!-- List of Existing Courts -->
    <section class="courts-section">
      <div class="section-header">
        <h2>Existing Courts</h2>
        <a href="courts.php" class="more-pill">Full Scheduler &rarr;</a>
      </div>

      <!-- Filter Tabs (Setting + Availability) -->
      <div class="tab-bar">
        <?php
        $tabs = ['all' => 'All Courts', 'Indoor' => 'Indoor', 'Outdoor' => 'Outdoor', 'Semi-outdoor' => 'Semi-outdoor'];
        foreach ($tabs as $key => $label) {
          $params = [
            'setting' => $key,
            'city' => $cityFilter !== 'all' ? $cityFilter : '',
            'q' => $q,
            'avail' => $availOnly ? '1' : ''
          ];
          $href = 'overview.php?' . http_build_query(array_filter($params, fn($val) => $val !== ''));
        ?>
          <a href="<?= h($href) ?>" class="tab-pill<?= $settingFilter === $key ? ' active' : '' ?>"><?= h($label) ?></a>
        <?php } ?>

        <?php
        $availParams = [
          'setting' => $settingFilter !== 'all' ? $settingFilter : '',
          'city' => $cityFilter !== 'all' ? $cityFilter : '',
          'q' => $q,
          'avail' => $availOnly ? '' : '1'
        ];
        $availHref = 'overview.php?' . http_build_query(array_filter($availParams, fn($val) => $val !== ''));
        ?>
        <a href="<?= h($availHref) ?>" class="tab-pill<?= $availOnly ? ' active' : '' ?>">Available Today</a>

        <?php if ($cityFilter !== 'all' || $settingFilter !== 'all' || $availOnly || $q !== '') { ?>
          <a href="overview.php" class="tab-pill reset-pill">Reset</a>
        <?php } ?>
      </div>

      <?php if (count($venuesByCity) === 0) { ?>
        <div class="empty-card">
          <p>No courts match your filter. <a href="overview.php">Reset search</a></p>
        </div>
      <?php } else { foreach ($venuesByCity as $cityName => $cityVenues) { ?>
        <div class="city-group">
          <div class="city-group-head">
            <span class="city-tag"><?= h($cityName) ?>, Cavite</span>
            <span class="city-count"><?= count($cityVenues) ?> <?= count($cityVenues) === 1 ? 'venue' : 'venues' ?></span>
          </div>

          <div class="court-grid">
            <?php foreach ($cityVenues as $v) {
              $vid = (int)$v['venue_id'];
              $free = (int)$v['free_slots'];
              $thumb = venueThumb($v['name'], $v['setting'], $v['photo'] ?? '');
            ?>
              <article class="court-card">
                <a href="courts.php?venue=<?= $vid ?>#avail" class="card-top-img">
                  <img src="<?= h($thumb) ?>" alt="<?= h($v['name']) ?> court">
                  <span class="card-float-badge <?= $free > 0 ? 'open' : 'full' ?>">
                    <?= $free > 0 ? $free . ' slots free today' : 'Full today' ?>
                  </span>
                </a>

                <div class="card-body">
                  <h3 class="card-title"><?= h($v['name']) ?></h3>
                  <p class="card-price"><?= h(rateText($v['rate_min'], $v['rate_max'])) ?></p>

                  <div class="card-meta-group">
                    <span class="meta-label">Court Details</span>
                    <div class="card-pills">
                      <span class="meta-pill"><?= h($v['setting']) ?></span>
                      <span class="meta-pill"><?= (int)$v['courts'] ?> <?= (int)$v['courts'] === 1 ? 'Court' : 'Courts' ?></span>
                      <span class="meta-pill"><?= h($cityName) ?></span>
                    </div>
                  </div>

                  <div class="card-actions">
                    <a href="courts.php?venue=<?= $vid ?>#avail" class="btn-card-primary">Book Now</a>
                    <a href="courts.php?venue=<?= $vid ?>" class="btn-card-outline">View Slots</a>
                  </div>
                </div>
              </article>
            <?php } ?>
          </div>
        </div>
      <?php } } ?>
    </section>

  </main>

  <!-- ==========================================
       RIGHT SIDEBAR: PLAYERS + STATS + ACTIVITY
       ========================================== -->
  <aside class="sidebar-right">

    <!-- Community Players -->
    <section class="right-card">
      <div class="right-head">
        <h3>Active Players</h3>
        <a href="openplay.php">Open Play</a>
      </div>
      <?php if (count($communityPlayers) === 0) { ?>
        <p class="side-muted">No other players listed yet.</p>
      <?php } else { ?>
        <div class="player-avatars">
          <?php foreach ($communityPlayers as $cp) { ?>
            <div class="mini-avatar" title="<?= h($cp['fullname']) ?>">
              <?php if (!empty($cp['avatar'])) { ?>
                <img src="<?= h($cp['avatar']) ?>" alt="<?= h($cp['fullname']) ?>">
              <?php } else { ?>
                <?= h($cp['initials']) ?>
              <?php } ?>
            </div>
          <?php } ?>
        </div>
      <?php } ?>
    </section>

    <!-- Court Activity / Total Spend Card -->
    <section class="right-card">
      <div class="right-head">
        <h3>Court Activity</h3>
        <span class="balance-num">₱<?= number_format($totalSpend) ?></span>
      </div>
      <p class="side-muted">Total court &amp; open play fees logged</p>

      <div class="activity-bars" aria-hidden="true">
        <span style="height: 35%"></span>
        <span style="height: 55%"></span>
        <span style="height: 40%"></span>
        <span style="height: 75%"></span>
        <span style="height: 60%"></span>
        <span style="height: 95%" class="highlight"></span>
        <span style="height: 70%"></span>
      </div>

      <div class="activity-foot">
        <span><?= h($profile['name']) ?></span>
        <strong class="gain">+<?= $totalHours ?> hrs played</strong>
      </div>
    </section>

    <!-- Recent Bookings / Notifications -->
    <section class="right-card">
      <div class="right-head">
        <h3>Recent Bookings</h3>
        <a href="dashboard.php">All History</a>
      </div>

      <?php if (count($recentActivity) === 0) { ?>
        <p class="side-muted">No recent bookings yet.</p>
      <?php } else { ?>
        <ul class="notif-list">
          <?php foreach ($recentActivity as $act) { ?>
            <li>
              <a href="<?= h($act['link']) ?>" class="notif-item">
                <span class="notif-dot"></span>
                <div class="notif-text">
                  <strong><?= h($act['title']) ?></strong>
                  <span><?= h($act['sub']) ?></span>
                </div>
                <small><?= h($act['badge']) ?></small>
              </a>
            </li>
          <?php } ?>
        </ul>
      <?php } ?>
    </section>

  </aside>

</div>

<footer class="site-footer">
  <p class="foot-note">&copy; 2026 PaddleUp. Court rentals and open play across Cavite.</p>

  <ul class="social-links" aria-label="Social media">
    <li>
      <a href="https://instagram.com" target="_blank" rel="noopener" aria-label="Instagram">
        <i class="bi bi-instagram"></i>
      </a>
    </li>
    <li>
      <a href="https://facebook.com" target="_blank" rel="noopener" aria-label="Facebook">
        <i class="bi bi-facebook"></i>
      </a>
    </li>
    <li>
      <a href="https://tiktok.com" target="_blank" rel="noopener" aria-label="TikTok">
        <i class="bi bi-tiktok"></i>
      </a>
    </li>
    <li>
      <a href="https://x.com" target="_blank" rel="noopener" aria-label="X">
        <i class="bi bi-twitter-x"></i>
      </a>
    </li>
  </ul>
</footer>

</body>
</html>