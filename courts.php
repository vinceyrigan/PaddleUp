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

function hourLabel($hr) {
    $hr = $hr % 24;
    $disp = ($hr % 12 === 0) ? 12 : ($hr % 12);
    return $disp . ($hr < 12 ? ' AM' : ' PM');
}

function rateText($min, $max) {
    if ($min === null || $min === '') return 'Rate not listed';
    $fMin = '₱' . number_format((int)$min);
    if ($max !== null && $max !== '' && (int)$max !== (int)$min) {
        return $fMin . '–₱' . number_format((int)$max) . '/hr';
    }
    return $fMin . '/hr';
}

function courtsUrl($params) {
    $clean = [];
    foreach ($params as $k => $v) {
        if ($v !== '' && $v !== null) {
            $clean[$k] = $v;
        }
    }
    return 'courts.php' . (count($clean) ? '?' . http_build_query($clean) : '');
}

$today = date('Y-m-d');
$nowhour = (int)date('G');

$q = trim((string)($_GET['q'] ?? ''));
$city = trim((string)($_GET['city'] ?? 'all'));
if ($city === '') $city = 'all';
$setting = trim((string)($_GET['setting'] ?? 'all'));
if ($setting === '') $setting = 'all';

$date = (string)($_GET['date'] ?? $today);
$parts = explode('-', $date);
if (count($parts) != 3 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]) || $date < $today) {
    $date = $today;
}

$minhour = ($date == $today) ? ($nowhour + 1) : 0;
$loggedin = (isset($_SESSION['user_id']) && isset($_SESSION['role']) && $_SESSION['role'] == 'player');

// 1. Load all venues
$sql = "SELECT v.venue_id, v.name, v.city, v.setting, v.rate_min, v.rate_max,
               (SELECT COUNT(*) FROM COURTS c WHERE c.venue_id = v.venue_id) AS courts,
               (SELECT COUNT(*)
                FROM COURTS c
                CROSS JOIN (VALUES (6),(7),(8),(9),(10),(11),(12),(13),(14),(15),(16),(17),(18),(19),(20),(21)) AS H(h)
                WHERE c.venue_id = v.venue_id
                  AND H.h >= $minhour
                  AND NOT EXISTS (SELECT 1 FROM RENTAL_SLOTS s
                                  WHERE s.court_id = c.court_id AND s.play_date = '$date' AND s.start_hour = H.h)
                  AND NOT EXISTS (SELECT 1 FROM BLOCKED_HOURS b
                                  WHERE b.venue_id = c.venue_id AND (b.court_id IS NULL OR b.court_id = c.court_id)
                                    AND b.block_date = '$date' AND H.h >= b.start_hour AND H.h < b.end_hour)
               ) AS free_slots
        FROM VENUES v
        ORDER BY v.city, v.name";
$result = sqlsrv_query($conn, $sql);
if ($result === false) {
    die(print_r(sqlsrv_errors(), true));
}

$allVenues = [];
$cities = [];
$venueById = [];
while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
    $vid = (int)$row['venue_id'];
    $allVenues[] = $row;
    $venueById[$vid] = $row;
    if (!in_array($row['city'], $cities)) {
        $cities[] = $row['city'];
    }
}
sort($cities);

$filteredVenues = array_filter($allVenues, function ($v) use ($city, $setting, $q) {
    if ($city !== 'all' && $v['city'] !== $city) return false;
    if ($setting !== 'all' && $v['setting'] !== $setting) return false;
    if ($q !== '' && stripos($v['name'], $q) === false) return false;
    return true;
});

// 2. Selected Venue Availability (replaces availability.php)
$selectedVenueId = isset($_GET['venue']) ? (int)$_GET['venue'] : 0;
$selectedVenue = ($selectedVenueId > 0 && isset($venueById[$selectedVenueId])) ? $venueById[$selectedVenueId] : null;

$hours = [6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21];
$courtlist = [];
$startIdx = isset($_GET['start']) ? max(0, min(15, (int)$_GET['start'])) : null;
$dur = isset($_GET['dur']) && in_array((int)$_GET['dur'], [1, 2, 3]) ? (int)$_GET['dur'] : 1;
$pickedRaw = (string)($_GET['picked'] ?? '');
$picked = [];
if ($pickedRaw !== '') {
    foreach (explode(',', $pickedRaw) as $p) {
        if ($p !== '' && ctype_digit($p)) {
            $picked[] = (int)$p;
        }
    }
    $picked = array_values(array_unique($picked));
    sort($picked);
}

if ($selectedVenue) {
    $vCourts = [];
    $resC = sqlsrv_query($conn, "SELECT court_id, name FROM COURTS WHERE venue_id = $selectedVenueId ORDER BY court_id");
    while ($r = sqlsrv_fetch_array($resC, SQLSRV_FETCH_ASSOC)) {
        $vCourts[] = $r;
    }

    $booked = [];
    $resB = sqlsrv_query($conn, "SELECT court_id, start_hour FROM RENTAL_SLOTS WHERE play_date = '$date' AND court_id IN (SELECT court_id FROM COURTS WHERE venue_id = $selectedVenueId)");
    while ($r = sqlsrv_fetch_array($resB, SQLSRV_FETCH_ASSOC)) {
        $booked[$r['court_id'] . '-' . $r['start_hour']] = true;
    }

    $blocks = [];
    $resBl = sqlsrv_query($conn, "SELECT court_id, start_hour, end_hour FROM BLOCKED_HOURS WHERE venue_id = $selectedVenueId AND block_date = '$date'");
    while ($r = sqlsrv_fetch_array($resBl, SQLSRV_FETCH_ASSOC)) {
        $blocks[] = $r;
    }

    foreach ($vCourts as $vc) {
        $slots = [];
        foreach ($hours as $hr) {
            $st = 'free';
            if ($date < $today || ($date == $today && $hr <= $nowhour)) {
                $st = 'blocked';
            } else {
                foreach ($blocks as $b) {
                    if (($b['court_id'] === null || $b['court_id'] == $vc['court_id']) && $hr >= $b['start_hour'] && $hr < $b['end_hour']) {
                        $st = 'blocked';
                    }
                }
                if ($st === 'free' && isset($booked[$vc['court_id'] . '-' . $hr])) {
                    $st = 'booked';
                }
            }
            $slots[] = $st;
        }
        $courtlist[] = ['id' => $vc['court_id'], 'name' => $vc['name'], 'slots' => $slots];
    }

    if ($startIdx === null) {
        $startIdx = 0;
        for ($hi = 0; $hi < count($hours); $hi++) {
            for ($ci = 0; $ci < count($courtlist); $ci++) {
                if ($courtlist[$ci]['slots'][$hi] === 'free') {
                    $startIdx = $hi;
                    break 2;
                }
            }
        }
    }

    $validPicked = [];
    foreach ($picked as $ci) {
        if (!isset($courtlist[$ci])) continue;
        if ($startIdx + $dur > count($hours)) continue;
        $isFree = true;
        for ($i = $startIdx; $i < $startIdx + $dur; $i++) {
            if ($courtlist[$ci]['slots'][$i] !== 'free') {
                $isFree = false;
                break;
            }
        }
        if ($isFree) $validPicked[] = $ci;
    }
    $picked = $validPicked;
}

$baseParams = [
    'q' => $q,
    'city' => $city !== 'all' ? $city : '',
    'setting' => $setting !== 'all' ? $setting : '',
    'date' => $date
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PaddleUp | Courts</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Boldonse&family=League+Spartan:wght@700&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="courtsstyle.css?v=3">
<style>
  body { background-color: #163521; color: #f3ead9; }
  a.fbtn, a.court, a.btn.sm { text-decoration: none; display: inline-block; }
  a.court { display: block; }
  .legend { padding-left: 0; }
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

  <section class="panel" aria-label="Search courts">
    <p class="eyebrow mb-0">Courts</p>
    <h1>Find a court</h1>

    <form method="get" action="courts.php">
      <?php if ($city !== 'all') { ?><input type="hidden" name="city" value="<?= h($city) ?>"><?php } ?>
      <?php if ($selectedVenueId > 0) { ?><input type="hidden" name="venue" value="<?= $selectedVenueId ?>"><?php } ?>

      <section class="filter-grid">
        <p class="fld mb-0">
          <label for="q">Venue or court name</label>
          <input type="search" id="q" name="q" value="<?= h($q) ?>" placeholder="e.g. Rim &amp; Rally">
        </p>
        <p class="fld mb-0">
          <label for="setting">Setting</label>
          <select id="setting" name="setting">
            <option value="all" <?= $setting === 'all' ? 'selected' : '' ?>>Indoor and outdoor</option>
            <option value="Indoor" <?= $setting === 'Indoor' ? 'selected' : '' ?>>Indoor</option>
            <option value="Outdoor" <?= $setting === 'Outdoor' ? 'selected' : '' ?>>Outdoor</option>
            <option value="Semi-outdoor" <?= $setting === 'Semi-outdoor' ? 'selected' : '' ?>>Semi-outdoor</option>
          </select>
        </p>
        <p class="fld mb-0">
          <label for="date">Date</label>
          <input type="date" id="date" name="date" value="<?= h($date) ?>" min="<?= h($today) ?>">
        </p>
      </section>

      <div class="mt-3">
        <button type="submit" class="btn sm">Apply filters</button>
      </div>
    </form>

    <section class="filters" aria-label="Filter by city">
      <a class="fbtn<?= $city === 'all' ? ' active' : '' ?>" href="<?= h(courtsUrl(array_merge($baseParams, ['city' => '']))) ?>">All cities</a>
      <?php foreach ($cities as $c) { ?>
        <a class="fbtn<?= $city === $c ? ' active' : '' ?>" href="<?= h(courtsUrl(array_merge($baseParams, ['city' => $c]))) ?>"><?= h($c) ?></a>
      <?php } ?>
    </section>
  </section>

  <p class="result-count mb-0"><?= count($filteredVenues) . (count($filteredVenues) === 1 ? ' venue found' : ' venues found') ?></p>

  <section class="venues" aria-label="Venues">
    <?php if (count($filteredVenues) === 0) { ?>
      <p class="empty">No venues match your search. Try another city or clear the filters.</p>
    <?php } else {
      $isToday = ($date === $today);
      $prettyDate = date('M j, Y', strtotime($date));
      foreach ($filteredVenues as $v) {
        $vid = (int)$v['venue_id'];
        $slotUrl = courtsUrl(array_merge($baseParams, ['venue' => $vid])) . '#avail';
    ?>
      <article class="venue<?= $selectedVenueId === $vid ? ' picked' : '' ?>">
        <h3><?= h($v['name']) ?></h3>
        <p class="v-place mb-0"><?= h($v['city']) ?>, Cavite</p>
        <p class="chips">
          <span class="chip"><?= h($v['setting']) ?></span>
          <span class="chip"><?= (int)$v['courts'] . ((int)$v['courts'] === 1 ? ' court' : ' courts') ?></span>
        </p>
        <p class="v-rate mb-0"><?= h(rateText($v['rate_min'], $v['rate_max'])) ?></p>
        <p class="v-free"><?= ((int)$v['free_slots'] > 0 ? (int)$v['free_slots'] . ' slots free ' : 'No slots free ') . ($isToday ? 'today' : 'on ' . $prettyDate) ?></p>
        <a class="btn sm" href="<?= h($slotUrl) ?>">View slots</a>
      </article>
    <?php } } ?>
  </section>

  <?php if ($selectedVenue) { ?>
    <section class="panel" id="avail" aria-label="Availability">
      <p class="eyebrow mb-0">Availability · <?= h(date('M j, Y', strtotime($date))) ?></p>
      <h2><?= h($selectedVenue['name']) ?></h2>
      <p class="avail-sub">
        <?= h($selectedVenue['city']) ?>, Cavite · <?= h($selectedVenue['setting']) ?> · <?= h(rateText($selectedVenue['rate_min'], $selectedVenue['rate_max'])) ?> ·
        <?= hourLabel($hours[$startIdx]) ?> to <?= hourLabel($hours[$startIdx] + $dur) ?>
      </p>

      <section class="ctl">
        <p class="ctl-label">Start time</p>
        <section class="filters" aria-label="Start time">
          <?php foreach ($hours as $hi => $hr) {
            $tUrl = courtsUrl(array_merge($baseParams, ['venue' => $selectedVenueId, 'start' => $hi, 'dur' => $dur])) . '#avail';
          ?>
            <a class="fbtn<?= $hi === $startIdx ? ' active' : '' ?>" href="<?= h($tUrl) ?>"><?= hourLabel($hr) ?></a>
          <?php } ?>
        </section>

        <p class="ctl-label">Duration</p>
        <section class="filters" aria-label="Duration">
          <?php foreach ([1, 2, 3] as $dOpt) {
            $dUrl = courtsUrl(array_merge($baseParams, ['venue' => $selectedVenueId, 'start' => $startIdx, 'dur' => $dOpt])) . '#avail';
          ?>
            <a class="fbtn<?= $dOpt === $dur ? ' active' : '' ?>" href="<?= h($dUrl) ?>"><?= $dOpt . ($dOpt === 1 ? ' hour' : ' hours') ?></a>
          <?php } ?>
        </section>
      </section>

      <ul class="legend">
        <li><span class="swatch s-free"></span>Available</li>
        <li><span class="swatch s-sel"></span>Selected</li>
        <li><span class="swatch s-booked"></span>Booked</li>
        <li><span class="swatch s-blocked"></span>Unavailable (closed by venue)</li>
      </ul>

      <section class="court-grid">
        <?php foreach ($courtlist as $ci => $c) {
          $st = 'free';
          if ($startIdx + $dur > count($c['slots'])) {
              $st = 'blocked';
          } else {
              for ($i = $startIdx; $i < $startIdx + $dur; $i++) {
                  if ($c['slots'][$i] === 'blocked') { $st = 'blocked'; break; }
                  if ($c['slots'][$i] === 'booked') { $st = 'booked'; }
              }
          }

          $isPicked = in_array($ci, $picked);
          $cls = $isPicked ? 'sel' : $st;
          $label = $isPicked ? 'Selected' : ($st === 'free' ? 'Free' : ($st === 'booked' ? 'Booked' : 'Closed'));

          if ($st === 'free') {
              $nextPicked = $isPicked ? array_diff($picked, [$ci]) : array_merge($picked, [$ci]);
              sort($nextPicked);
              $cUrl = courtsUrl(array_merge($baseParams, [
                  'venue' => $selectedVenueId,
                  'start' => $startIdx,
                  'dur' => $dur,
                  'picked' => implode(',', $nextPicked)
              ])) . '#avail';
        ?>
          <a class="court <?= $cls ?>" href="<?= h($cUrl) ?>" aria-label="<?= h($c['name']) ?>, <?= $label ?>">
            <span class="court-tag"><b><?= h($c['name']) ?></b><small><?= $label ?></small></span>
          </a>
        <?php } else { ?>
          <button type="button" class="court <?= $cls ?>" disabled aria-label="<?= h($c['name']) ?>, <?= $label ?>">
            <span class="court-tag"><b><?= h($c['name']) ?></b><small><?= $label ?></small></span>
          </button>
        <?php } } ?>
      </section>

      <?php if (count($picked) > 0) {
        $pickedNames = [];
        $keys = [];
        foreach ($picked as $ci) {
            $pickedNames[] = $courtlist[$ci]['name'];
            for ($i = 0; $i < $dur; $i++) {
                $keys[] = $ci . '-' . ($startIdx + $i);
            }
        }
        $fromHour = $hours[$startIdx];
        $bookingUrl = 'booking.php?venue=' . $selectedVenueId . '&date=' . urlencode($date) . '&slots=' . implode(',', $keys);
        $goUrl = $loggedin ? $bookingUrl : ('login.php?role=player&next=' . urlencode($bookingUrl));
      ?>
        <aside class="pick-bar">
          <p class="mb-0"><?= h(implode(', ', $pickedNames)) ?> · <?= hourLabel($fromHour) ?> – <?= hourLabel($fromHour + $dur) ?></p>
          <a class="hero-btn sm" href="<?= h($goUrl) ?>"><?= $loggedin ? 'Continue to booking' : 'Log in to book' ?></a>
        </aside>
      <?php } ?>
    </section>
  <?php } ?>

</main>

</body>
</html>