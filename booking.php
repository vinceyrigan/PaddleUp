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
$mode = 'confirm';
$message = '';

// 1. Player must be logged in
if (!isset($_SESSION['user_id'])) {
    $nextUrl = 'booking.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
    header("Location: login.php?role=player&next=" . urlencode($nextUrl));
    exit;
}
$userid = (int)$_SESSION['user_id'];
if (!isset($_SESSION['role']) || $_SESSION['role'] != 'player') {
    $mode = 'error';
    $message = 'Court rentals are booked from a player account. Log out and log in as a player to book.';
}

$playerName = '';
$uLookup = sqlsrv_query($conn, "SELECT fullname FROM USERS WHERE user_id = $userid");
if ($uLookup && ($uData = sqlsrv_fetch_array($uLookup, SQLSRV_FETCH_ASSOC))) {
    $playerName = (string)($uData['fullname'] ?? '');
}

// 2. Show receipt
if ($mode == 'confirm' && isset($_GET['receipt'])) {
    $receiptId = (int)$_GET['receipt'];
    $sql = "SELECT r.receipt_no, r.status, r.hours, r.start_hour, r.courts_label, r.amount_total,
                   CONVERT(varchar(10), r.play_date, 23) AS d,
                   CONVERT(varchar(16), r.created_at, 120) AS made,
                   v.name AS vname, v.city, v.address, v.rate_min
            FROM RENTALS r
            JOIN VENUES v ON v.venue_id = r.venue_id
            WHERE r.rental_id = $receiptId AND r.user_id = $userid";
    $result = sqlsrv_query($conn, $sql);
    if ($result === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $receipt = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
    if ($receipt) {
        $mode = 'receipt';
    } else {
        $mode = 'error';
        $message = 'We could not find that receipt in your account.';
    }
}

// 3. Read booking details
if ($mode == 'confirm') {
    $input = $_GET;
    if ($_SERVER['REQUEST_METHOD'] == 'POST') {
        $input = $_POST;
    }

    $venueid = isset($input['venue']) ? (int)$input['venue'] : 0;
    $date = isset($input['date']) ? (string)$input['date'] : '';
    $slottext = isset($input['slots']) ? (string)$input['slots'] : '';

    $sql = "SELECT name, city, rate_min FROM VENUES WHERE venue_id = $venueid";
    $result = sqlsrv_query($conn, $sql);
    if ($result === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $venue = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);

    $parts = explode('-', $date);
    $datevalid = (count($parts) == 3 && checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]));

    if (!$venue || !$datevalid || $date < $today || $slottext == '') {
        $mode = 'error';
        $message = 'This booking link is not valid. Pick your court and time again.';
    }
}

// 4. Parse selected court-hour pairs
if ($mode == 'confirm') {
    $courtnumbers = [];
    $hournumbers = [];
    $pairs = [];
    foreach (explode(',', $slottext) as $piece) {
        if (!preg_match('/^(\d{1,2})-(\d{1,2})$/', $piece, $m)) {
            $mode = 'error';
            $message = 'This booking link is not valid. Pick your court and time again.';
            break;
        }
        $courtnumbers[(int)$m[1]] = true;
        $hournumbers[(int)$m[2]] = true;
        $pairs[(int)$m[1] . '-' . (int)$m[2]] = true;
    }
}
if ($mode == 'confirm') {
    $courtnumbers = array_keys($courtnumbers);
    $hournumbers = array_keys($hournumbers);
    sort($courtnumbers);
    sort($hournumbers);

    $ok = (count($pairs) == count($courtnumbers) * count($hournumbers));
    $ok = ($ok && count($hournumbers) <= 4);
    $ok = ($ok && end($hournumbers) - $hournumbers[0] == count($hournumbers) - 1);
    $ok = ($ok && end($hournumbers) <= 15);
    if (!$ok) {
        $mode = 'error';
        $message = 'This booking link is not valid. Pick your court and time again.';
    }
}

// 5. Verify courts and slot availability
if ($mode == 'confirm') {
    $courts = [];
    $sql = "SELECT court_id, name FROM COURTS WHERE venue_id = $venueid ORDER BY court_id";
    $result = sqlsrv_query($conn, $sql);
    if ($result === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
        $courts[] = $row;
    }

    $pickedcourts = [];
    foreach ($courtnumbers as $c) {
        if (!isset($courts[$c])) {
            $mode = 'error';
            $message = 'This booking link is not valid. Pick your court and time again.';
            break;
        }
        $courtid = (int)$courts[$c]['court_id'];
        $pickedcourts[$courtid] = $courts[$c]['name'];

        foreach ($hournumbers as $h) {
            $hour = 6 + $h;

            if ($date == $today && $hour <= (int)date('G')) {
                $mode = 'error';
            }

            $sql = "SELECT COUNT(*) AS n FROM RENTAL_SLOTS
                    WHERE court_id = $courtid AND play_date = '$date' AND start_hour = $hour";
            $result = sqlsrv_query($conn, $sql);
            $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if ($row && $row['n'] > 0) {
                $mode = 'error';
            }

            $sql = "SELECT COUNT(*) AS n FROM BLOCKED_HOURS
                    WHERE venue_id = $venueid AND (court_id IS NULL OR court_id = $courtid)
                      AND block_date = '$date' AND $hour >= start_hour AND $hour < end_hour";
            $result = sqlsrv_query($conn, $sql);
            $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if ($row && $row['n'] > 0) {
                $mode = 'error';
            }

            if ($mode == 'error') {
                $message = 'Someone else booked it, or the venue closed it, while you were choosing. Please pick another time.';
                break 2;
            }
        }
    }
}

// 6. Save booking when confirmed
if ($mode == 'confirm') {
    $starthour = 6 + $hournumbers[0];
    $hours = count($hournumbers);
    $slotcount = count($pickedcourts) * $hours;
    $courtlabel = implode(', ', $pickedcourts);
    $courtlabelSql = str_replace("'", "''", $courtlabel);
    $customerNameSql = str_replace("'", "''", $playerName);

    $rate = $venue['rate_min'];
    $amount = null;
    if ($rate !== null) {
        $amount = $rate * $slotcount;
    }
    $amountSql = ($amount === null) ? "NULL" : (int)$amount;

    if ($_SERVER['REQUEST_METHOD'] == 'POST') {
        $sql = "INSERT INTO RENTALS (user_id, customer_name, venue_id, play_date, start_hour, hours, courts_label, slot_count, amount_total, status, created_at)
                VALUES ($userid, '$customerNameSql', $venueid, '$date', $starthour, $hours, '$courtlabelSql', $slotcount, $amountSql, 'Confirmed', GETDATE())";
        $result = sqlsrv_query($conn, $sql);
        if ($result === false) {
            die(print_r(sqlsrv_errors(), true));
        }

        $sql = "SELECT MAX(rental_id) AS id FROM RENTALS WHERE user_id = $userid";
        $result = sqlsrv_query($conn, $sql);
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        $rentalid = (int)$row['id'];

        $receiptNo = 'PU-' . date('Ymd') . '-' . $rentalid;
        $receiptNoSql = str_replace("'", "''", $receiptNo);
        sqlsrv_query($conn, "UPDATE RENTALS SET receipt_no = '$receiptNoSql' WHERE rental_id = $rentalid");

        $failed = false;
        foreach ($pickedcourts as $courtid => $courtname) {
            $cid = (int)$courtid;
            for ($i = 0; $i < $hours; $i++) {
                $slotHour = $starthour + $i;
                $sql = "INSERT INTO RENTAL_SLOTS (rental_id, court_id, play_date, start_hour)
                        VALUES ($rentalid, $cid, '$date', $slotHour)";
                $result = sqlsrv_query($conn, $sql);
                if ($result === false) {
                    $failed = true;
                }
            }
        }

        if ($failed) {
            sqlsrv_query($conn, "DELETE FROM RENTAL_SLOTS WHERE rental_id = $rentalid");
            sqlsrv_query($conn, "DELETE FROM RENTALS WHERE rental_id = $rentalid");
            $mode = 'error';
            $message = 'Someone else just booked one of these hours. Please pick another time.';
        } else {
            header("Location: booking.php?receipt=$rentalid");
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PaddleUp | Booking</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Boldonse&family=League+Spartan:wght@700&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="courtsstyle.css?v=3">
<link rel="stylesheet" href="bookingstyle.css?v=1">
<style>
  body { background-color: #163521; color: #f3ead9; }
</style>
</head>
<body>

<header class="header">
  <img src="images/paddleuplogo.png" alt="PaddleUp" class="logo">
  <nav class="nav">
    <a href="homepage.php">Home</a>
    <a href="courts.php" class="active">Courts</a>
    <a href="openplay.php">Open Play</a>
    <a href="dashboard.php">Profile</a>
  </nav>
</header>

<main class="courts-page">

<?php if ($mode == 'error') { ?>

  <section class="panel">
    <p class="eyebrow mb-0">Booking</p>
    <h1>Nothing booked</h1>
    <p class="book-note"><?= h($message) ?></p>
    <p class="book-actions mb-0"><a class="hero-btn sm" href="courts.php">Back to courts</a></p>
  </section>

<?php } elseif ($mode == 'receipt') { ?>

  <section class="panel receipt">
    <p class="eyebrow mb-0">Receipt</p>
    <h1><?= h($receipt['receipt_no'] ?: ('#' . $receiptId)) ?></h1>
    <?php if ($receipt['status'] == 'Cancelled') { ?>
      <p class="book-note">This booking was cancelled.</p>
    <?php } else { ?>
      <p class="book-note">Your court is reserved. Show this receipt at the venue.</p>
    <?php } ?>
    <dl class="book-list">
      <dt>Venue</dt><dd><?= h($receipt['vname']) ?>, <?= h($receipt['city']) ?><br><small><?= h($receipt['address']) ?></small></dd>
      <dt>Date</dt><dd><?= h(date('D, M j, Y', strtotime($receipt['d']))) ?></dd>
      <dt>Time</dt><dd><?= h(date('g:i A', mktime($receipt['start_hour'], 0))) ?> – <?= h(date('g:i A', mktime($receipt['start_hour'] + $receipt['hours'], 0))) ?></dd>
      <dt>Courts</dt><dd><?= h($receipt['courts_label']) ?></dd>
      <dt>Total</dt>
      <dd>
        <?php if ($receipt['amount_total'] === null) { ?>
          Rate not listed. Pay the venue directly.
        <?php } else { ?>
          ₱<?= number_format($receipt['amount_total']) ?> <small>(₱<?= number_format($receipt['rate_min']) ?>/hr per court)</small>
        <?php } ?>
      </dd>
      <dt>Booked on</dt><dd><?= h($receipt['made']) ?></dd>
      <dt>Status</dt><dd><?= h($receipt['status']) ?></dd>
    </dl>
    <p class="book-actions mb-0">
      <a class="hero-btn sm" href="dashboard.php">Back to profile</a>
      <a class="btn sm" href="courts.php">Book another court</a>
    </p>
  </section>

<?php } else { ?>

  <section class="panel receipt">
    <p class="eyebrow mb-0">Booking</p>
    <h1>Confirm your booking</h1>
    <dl class="book-list">
      <dt>Venue</dt><dd><?= h($venue['name']) ?>, <?= h($venue['city']) ?></dd>
      <dt>Date</dt><dd><?= h(date('D, M j, Y', strtotime($date))) ?></dd>
      <dt>Time</dt><dd><?= h(date('g:i A', mktime($starthour, 0))) ?> – <?= h(date('g:i A', mktime($starthour + $hours, 0))) ?> (<?= $hours ?> hour/s)</dd>
      <dt>Courts</dt><dd><?= h($courtlabel) ?></dd>
      <dt>Total</dt>
      <dd>
        <?php if ($amount === null) { ?>
          Rate not listed. Pay the venue directly.
        <?php } else { ?>
          ₱<?= number_format($amount) ?> <small>(₱<?= number_format($rate) ?>/hr per court)</small>
        <?php } ?>
      </dd>
    </dl>
    <form method="post" action="booking.php" class="book-actions">
      <input type="hidden" name="venue" value="<?= (int)$venueid ?>">
      <input type="hidden" name="date" value="<?= h($date) ?>">
      <input type="hidden" name="slots" value="<?= h($slottext) ?>">
      <button type="submit" class="hero-btn sm">Confirm booking</button>
      <a class="btn sm" href="courts.php">Cancel</a>
    </form>
  </section>

<?php } ?>

</main>
</body>
</html>