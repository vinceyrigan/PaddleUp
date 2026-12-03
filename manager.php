<?php
session_start();

// Variables for the database
$serverName = "LAPTOP-7T6JPRCH\SQLEXPRESS";
$connectionOptions = [
    "Database" => "PaddleUp",
    "uid" => "",
    "PWD" => "",
    "CharacterSet" => "UTF-8"
];

// Connection to the Database
$conn = sqlsrv_connect($serverName, $connectionOptions);
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}

function stopJson($code, $message) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message]);
    exit;
}

$isApiRequest = ($_SERVER['REQUEST_METHOD'] === 'POST') || (isset($_GET['format']) && $_GET['format'] === 'json');

// Verify manager login
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'manager') {
    if ($isApiRequest) {
        stopJson(401, 'login');
    }
    header("Location: login.php?role=manager&next=manager.php");
    exit;
}
$userid = (int)$_SESSION['user_id'];

// Resolve active venue for this manager
$venueid = 0;
if (isset($_SESSION['venue_id'])) {
    $sid = (int)$_SESSION['venue_id'];
    $result = sqlsrv_query($conn, "SELECT venue_id FROM VENUES WHERE venue_id = $sid AND manager_id = $userid");
    if ($result && ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC))) {
        $venueid = (int)$row['venue_id'];
    }
}
if ($venueid === 0) {
    $result = sqlsrv_query($conn, "SELECT TOP 1 venue_id FROM VENUES WHERE manager_id = $userid ORDER BY venue_id");
    if ($result && ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC))) {
        $venueid = (int)$row['venue_id'];
        $_SESSION['venue_id'] = $venueid;
    }
}

// ==========================================
// 1. HANDLE ALL POST ACTIONS (JSON API)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $input = json_decode(file_get_contents('php://input'), true);
    $action = isset($input['action']) ? (string)$input['action'] : '';
    $today = date('Y-m-d');
    $nowhour = (int)date('G');

    // --- VENUE LIST ACTIONS (no active venue required) ---
    if ($action === 'create_venue') {
        $name = trim((string)($input['name'] ?? ''));
        $city = trim((string)($input['city'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $phone = trim((string)($input['phone'] ?? ''));
        $setting = (string)($input['setting'] ?? 'Indoor');
        if ($setting !== 'Outdoor' && $setting !== 'Semi-outdoor') {
            $setting = 'Indoor';
        }

        $numcourts = (int)($input['courts'] ?? 1);
        if ($numcourts < 1) $numcourts = 1;
        if ($numcourts > 50) $numcourts = 50;

        $rateSql = "NULL";
        if (isset($input['rate']) && $input['rate'] !== '') {
            $rate = (int)$input['rate'];
            if ($rate < 0) stopJson(400, 'The rate cannot be negative.');
            $rateSql = (string)$rate;
        }

        if ($name === '' || $city === '' || $address === '' || $phone === '') {
            stopJson(400, 'Please fill in the venue name, city, address and contact number.');
        }

        $nameSql = str_replace("'", "''", $name);
        $citySql = str_replace("'", "''", $city);
        $addressSql = str_replace("'", "''", $address);
        $phoneSql = str_replace("'", "''", $phone);

        $sql = "INSERT INTO VENUES (manager_id, name, city, address, phone, setting, rate_min, rate_max)
                VALUES ($userid, '$nameSql', '$citySql', '$addressSql', '$phoneSql', '$setting', $rateSql, $rateSql)";
        $result = sqlsrv_query($conn, $sql);
        if ($result === false) die(print_r(sqlsrv_errors(), true));

        $result = sqlsrv_query($conn, "SELECT MAX(venue_id) AS venue_id FROM VENUES WHERE manager_id = $userid");
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        $newid = (int)$row['venue_id'];

        for ($i = 1; $i <= $numcourts; $i++) {
            $result = sqlsrv_query($conn, "INSERT INTO COURTS (venue_id, name) VALUES ($newid, 'Court $i')");
            if ($result === false) die(print_r(sqlsrv_errors(), true));
        }

        $_SESSION['venue_id'] = $newid;
        echo json_encode(['ok' => true, 'message' => "$name was created with $numcourts court(s)."]);
        exit;
    }

    if ($action === 'claim_venue') {
        $id = (int)($input['id'] ?? 0);
        $result = sqlsrv_query($conn, "UPDATE VENUES SET manager_id = $userid WHERE venue_id = $id AND manager_id IS NULL");
        if ($result === false) die(print_r(sqlsrv_errors(), true));
        if (sqlsrv_rows_affected($result) < 1) {
            stopJson(409, 'That venue already has a manager, or it does not exist.');
        }
        $_SESSION['venue_id'] = $id;
        echo json_encode(['ok' => true, 'message' => 'The venue is now yours. You can manage its courts, open play and rentals.']);
        exit;
    }

    if ($action === 'switch_venue') {
        $id = (int)($input['id'] ?? 0);
        $result = sqlsrv_query($conn, "SELECT name FROM VENUES WHERE venue_id = $id AND manager_id = $userid");
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        if (!$row) stopJson(404, 'Venue not found.');
        $_SESSION['venue_id'] = $id;
        echo json_encode(['ok' => true, 'message' => 'Now working on ' . $row['name'] . '.']);
        exit;
    }

    // All remaining actions require an active venue
    if ($venueid === 0) {
        stopJson(404, 'Choose, claim or create a venue first.');
    }

    // --- VENUE DETAILS & COURTS ---
    if ($action === 'update_venue') {
        $name = trim((string)($input['name'] ?? ''));
        $address = trim((string)($input['address'] ?? ''));
        $phone = trim((string)($input['phone'] ?? ''));
        $setting = (string)($input['setting'] ?? 'Indoor');
        if ($setting !== 'Outdoor' && $setting !== 'Semi-outdoor') {
            $setting = 'Indoor';
        }

        $rateSql = "NULL";
        if (isset($input['rate']) && $input['rate'] !== '') {
            $rate = (int)$input['rate'];
            if ($rate < 0) stopJson(400, 'The rate cannot be negative.');
            $rateSql = (string)$rate;
        }

        if ($name === '' || $address === '' || $phone === '') {
            stopJson(400, 'Please fill in the venue name, address and contact number.');
        }

        $nameSql = str_replace("'", "''", $name);
        $addressSql = str_replace("'", "''", $address);
        $phoneSql = str_replace("'", "''", $phone);

        $sql = "UPDATE VENUES SET name = '$nameSql', address = '$addressSql', phone = '$phoneSql',
                setting = '$setting', rate_min = $rateSql, rate_max = $rateSql
                WHERE venue_id = $venueid";
        $result = sqlsrv_query($conn, $sql);
        if ($result === false) die(print_r(sqlsrv_errors(), true));

        echo json_encode(['ok' => true, 'message' => 'Venue details saved.']);
        exit;
    }

    if ($action === 'add_court') {
        $result = sqlsrv_query($conn, "SELECT COUNT(*) AS n FROM COURTS WHERE venue_id = $venueid");
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        if ($row['n'] >= 50) stopJson(409, 'A venue can have up to 50 courts.');
        $newname = 'Court ' . ($row['n'] + 1);

        $result = sqlsrv_query($conn, "INSERT INTO COURTS (venue_id, name) VALUES ($venueid, '$newname')");
        if ($result === false) die(print_r(sqlsrv_errors(), true));

        echo json_encode(['ok' => true, 'message' => "$newname was added."]);
        exit;
    }

    // --- OPEN PLAY SESSIONS ---
    if ($action === 'save_session') {
        $id = (int)($input['id'] ?? 0);
        $title = trim((string)($input['title'] ?? ''));
        $date = (string)($input['date'] ?? '');
        $time = (string)($input['time'] ?? '');
        $hours = (int)($input['hours'] ?? 0);
        $skill = (string)($input['skill'] ?? '');
        $fee = (int)($input['fee'] ?? -1);
        $cap = (int)($input['cap'] ?? 0);

        $parts = explode('-', $date);
        if ($title === '' || strlen($title) > 120) stopJson(400, 'Please enter a session title.');
        if (count($parts) !== 3 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) stopJson(400, 'Please pick a valid date.');
        if ($date < $today) stopJson(400, 'The date cannot be in the past.');
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) stopJson(400, 'Please pick a start time.');
        if ($hours < 1 || $hours > 6) stopJson(400, 'The session length must be 1 to 6 hours.');
        $skills = ['All levels', 'Beginner', 'Beginner–Intermediate', 'Intermediate', 'Advanced'];
        if (!in_array($skill, $skills)) stopJson(400, 'Please pick a skill level.');
        if ($fee < 0) stopJson(400, 'The fee cannot be negative.');
        if ($cap < 2 || $cap > 100) stopJson(400, 'The number of slots must be from 2 to 100.');

        $titleSql = str_replace("'", "''", $title);
        $skillSql = str_replace("'", "''", $skill);

        if ($id === 0) {
            $sql = "INSERT INTO OPENPLAY (venue_id, title, play_date, start_time, hours, skill, fee, cap)
                    VALUES ($venueid, '$titleSql', '$date', '$time', $hours, '$skillSql', $fee, $cap)";
            $result = sqlsrv_query($conn, $sql);
            if ($result === false) die(print_r(sqlsrv_errors(), true));
            echo json_encode(['ok' => true, 'message' => 'Open play session created.']);
            exit;
        }

        $result = sqlsrv_query($conn, "SELECT session_id FROM OPENPLAY WHERE session_id = $id AND venue_id = $venueid");
        if (!sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) stopJson(404, 'Session not found.');

        $result = sqlsrv_query($conn, "SELECT COALESCE(SUM(slots), 0) AS taken FROM OPENPLAY_SIGNUPS WHERE session_id = $id AND waitlist = 0");
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        if ($cap < $row['taken']) {
            stopJson(409, 'Already ' . $row['taken'] . ' slots are taken. Remove players first, or keep at least ' . $row['taken'] . ' slots.');
        }

        $sql = "UPDATE OPENPLAY SET title = '$titleSql', play_date = '$date', start_time = '$time',
                hours = $hours, skill = '$skillSql', fee = $fee, cap = $cap
                WHERE session_id = $id AND venue_id = $venueid";
        $result = sqlsrv_query($conn, $sql);
        if ($result === false) die(print_r(sqlsrv_errors(), true));

        $moved = 0;
        while (true) {
            $result = sqlsrv_query($conn, "SELECT TOP 1 signup_id, slots FROM OPENPLAY_SIGNUPS WHERE session_id = $id AND waitlist = 1 ORDER BY created_at, signup_id");
            $first = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if (!$first) break;

            $result = sqlsrv_query($conn, "SELECT COALESCE(SUM(slots), 0) AS taken FROM OPENPLAY_SIGNUPS WHERE session_id = $id AND waitlist = 0");
            $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if ($cap - $row['taken'] < $first['slots']) break;

            $sid = (int)$first['signup_id'];
            sqlsrv_query($conn, "UPDATE OPENPLAY_SIGNUPS SET waitlist = 0, created_at = SYSDATETIME() WHERE signup_id = $sid");
            $moved++;
        }

        $message = 'Open play session saved.';
        if ($moved > 0) $message .= " $moved player(s) moved up from the waitlist.";
        echo json_encode(['ok' => true, 'message' => $message]);
        exit;
    }

    if ($action === 'delete_session') {
        $id = (int)($input['id'] ?? 0);
        sqlsrv_query($conn, "DELETE FROM OPENPLAY_SIGNUPS WHERE session_id = $id AND session_id IN (SELECT session_id FROM OPENPLAY WHERE venue_id = $venueid)");
        $result = sqlsrv_query($conn, "DELETE FROM OPENPLAY WHERE session_id = $id AND venue_id = $venueid");
        if ($result === false) die(print_r(sqlsrv_errors(), true));
        echo json_encode(['ok' => true, 'message' => 'Open play session deleted.']);
        exit;
    }

    if ($action === 'remove_player') {
        $signup = (int)($input['signup'] ?? 0);
        $sql = "SELECT g.session_id, s.cap FROM OPENPLAY_SIGNUPS g JOIN OPENPLAY s ON s.session_id = g.session_id
                WHERE g.signup_id = $signup AND s.venue_id = $venueid";
        $result = sqlsrv_query($conn, $sql);
        $found = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        if (!$found) stopJson(404, 'Player not found.');
        $id = (int)$found['session_id'];
        $cap = (int)$found['cap'];

        sqlsrv_query($conn, "DELETE FROM OPENPLAY_SIGNUPS WHERE signup_id = $signup");

        $moved = 0;
        while (true) {
            $result = sqlsrv_query($conn, "SELECT TOP 1 signup_id, slots FROM OPENPLAY_SIGNUPS WHERE session_id = $id AND waitlist = 1 ORDER BY created_at, signup_id");
            $first = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if (!$first) break;

            $result = sqlsrv_query($conn, "SELECT COALESCE(SUM(slots), 0) AS taken FROM OPENPLAY_SIGNUPS WHERE session_id = $id AND waitlist = 0");
            $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if ($cap - $row['taken'] < $first['slots']) break;

            $sid = (int)$first['signup_id'];
            sqlsrv_query($conn, "UPDATE OPENPLAY_SIGNUPS SET waitlist = 0, created_at = SYSDATETIME() WHERE signup_id = $sid");
            $moved++;
        }

        $message = 'Player removed.';
        if ($moved > 0) $message .= " $moved player(s) moved up from the waitlist.";
        echo json_encode(['ok' => true, 'message' => $message]);
        exit;
    }

    // --- BLOCKED HOURS ---
    if ($action === 'add_block') {
        $court = (int)($input['court'] ?? 0);
        $date = (string)($input['date'] ?? '');
        $start = (int)($input['start'] ?? 0);
        $end = (int)($input['end'] ?? 0);
        $reason = trim((string)($input['reason'] ?? ''));

        $parts = explode('-', $date);
        if (count($parts) !== 3 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) stopJson(400, 'Please pick a valid date.');
        if ($date < $today) stopJson(400, 'The date cannot be in the past.');
        if ($start < 6 || $start > 21 || $end < 7 || $end > 22 || $end <= $start) {
            stopJson(400, 'Pick hours between 6 AM and 10 PM, and the end must be after the start.');
        }
        if (strlen($reason) > 100) stopJson(400, 'The reason is too long.');

        if ($court !== 0) {
            $result = sqlsrv_query($conn, "SELECT court_id FROM COURTS WHERE court_id = $court AND venue_id = $venueid");
            if (!sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) stopJson(404, 'Court not found.');
        }

        $sql = "SELECT COUNT(*) AS n FROM RENTAL_SLOTS s JOIN COURTS c ON c.court_id = s.court_id
                WHERE c.venue_id = $venueid AND s.play_date = '$date' AND s.start_hour >= $start AND s.start_hour < $end
                  AND ($court = 0 OR s.court_id = $court)";
        $result = sqlsrv_query($conn, $sql);
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        if ($row['n'] > 0) {
            stopJson(409, $row['n'] . ' booked hour(s) are in that time. Cancel those rentals first, then block the hours.');
        }

        $courtidSql = ($court !== 0) ? (string)$court : "NULL";
        $reasonSql = str_replace("'", "''", $reason);
        $sql = "INSERT INTO BLOCKED_HOURS (venue_id, court_id, block_date, start_hour, end_hour, reason)
                VALUES ($venueid, $courtidSql, '$date', $start, $end, '$reasonSql')";
        $result = sqlsrv_query($conn, $sql);
        if ($result === false) die(print_r(sqlsrv_errors(), true));

        echo json_encode(['ok' => true, 'message' => 'Hours blocked. Players will see them as closed.']);
        exit;
    }

    if ($action === 'delete_block') {
        $id = (int)($input['id'] ?? 0);
        $result = sqlsrv_query($conn, "DELETE FROM BLOCKED_HOURS WHERE block_id = $id AND venue_id = $venueid");
        if ($result === false) die(print_r(sqlsrv_errors(), true));
        echo json_encode(['ok' => true, 'message' => 'Hours opened again.']);
        exit;
    }

    // --- COURT RENTALS ---
    if ($action === 'create_rental') {
        $court = (int)($input['court'] ?? 0);
        $date = (string)($input['date'] ?? '');
        $start = (int)($input['start'] ?? 0);
        $hours = (int)($input['hours'] ?? 0);
        $email = strtolower(trim((string)($input['email'] ?? '')));
        $customer = trim((string)($input['customer'] ?? ''));

        $parts = explode('-', $date);
        if (count($parts) !== 3 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) stopJson(400, 'Please pick a valid date.');
        if ($date < $today) stopJson(400, 'The date cannot be in the past.');
        if ($start < 6 || $start > 21) stopJson(400, 'The start time must be from 6 AM to 9 PM.');
        if ($hours < 1 || $hours > 4 || $start + $hours > 22) stopJson(400, 'The rental must be 1 to 4 hours and end by 10 PM.');

        $result = sqlsrv_query($conn, "SELECT name FROM COURTS WHERE court_id = $court AND venue_id = $venueid");
        $courtrow = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        if (!$courtrow) stopJson(404, 'Please pick a court.');

        $playeridSql = "NULL";
        if ($email !== '') {
            $emailSql = str_replace("'", "''", $email);
            $result = sqlsrv_query($conn, "SELECT user_id, fullname FROM USERS WHERE email = '$emailSql' AND role = 'player'");
            $player = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if (!$player) {
                stopJson(404, 'No player account has that email. Leave the email empty and type a customer name for a walk-in.');
            }
            $playeridSql = (string)((int)$player['user_id']);
            $customer = $player['fullname'];
        } elseif ($customer === '') {
            stopJson(400, 'Type the player email, or a customer name for a walk-in.');
        }

        for ($i = 0; $i < $hours; $i++) {
            $hour = $start + $i;
            if ($date === $today && $hour <= $nowhour) stopJson(409, 'That time already passed.');

            $result = sqlsrv_query($conn, "SELECT COUNT(*) AS n FROM RENTAL_SLOTS WHERE court_id = $court AND play_date = '$date' AND start_hour = $hour");
            $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if ($row['n'] > 0) stopJson(409, 'That court is already booked at ' . date('g A', mktime($hour, 0)) . '.');

            $sql = "SELECT COUNT(*) AS n FROM BLOCKED_HOURS
                    WHERE venue_id = $venueid AND (court_id IS NULL OR court_id = $court) AND block_date = '$date' AND $hour >= start_hour AND $hour < end_hour";
            $result = sqlsrv_query($conn, $sql);
            $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
            if ($row['n'] > 0) stopJson(409, 'That court is closed at ' . date('g A', mktime($hour, 0)) . '.');
        }

        $result = sqlsrv_query($conn, "SELECT rate_min FROM VENUES WHERE venue_id = $venueid");
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        $amountSql = "NULL";
        if ($row['rate_min'] !== null) {
            $amountSql = (string)($row['rate_min'] * $hours);
        }

        $customerSql = str_replace("'", "''", $customer);
        $courtNameSql = str_replace("'", "''", $courtrow['name']);

        $sql = "INSERT INTO RENTALS (user_id, customer_name, venue_id, play_date, start_hour, hours, courts_label, slot_count, amount_total, status, created_at)
                VALUES ($playeridSql, '$customerSql', $venueid, '$date', $start, $hours, '$courtNameSql', $hours, $amountSql, 'Confirmed', GETDATE())";
        $result = sqlsrv_query($conn, $sql);
        if ($result === false) die(print_r(sqlsrv_errors(), true));

        $result = sqlsrv_query($conn, "SELECT MAX(rental_id) AS id FROM RENTALS WHERE venue_id = $venueid");
        $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        $rentalid = (int)$row['id'];

        $receiptNo = 'PU-' . date('Ymd') . '-' . $rentalid;
        sqlsrv_query($conn, "UPDATE RENTALS SET receipt_no = '$receiptNo' WHERE rental_id = $rentalid");

        $failed = false;
        for ($i = 0; $i < $hours; $i++) {
            $slotHour = $start + $i;
            $result = sqlsrv_query($conn, "INSERT INTO RENTAL_SLOTS (rental_id, court_id, play_date, start_hour) VALUES ($rentalid, $court, '$date', $slotHour)");
            if ($result === false) $failed = true;
        }
        if ($failed) {
            sqlsrv_query($conn, "DELETE FROM RENTAL_SLOTS WHERE rental_id = $rentalid");
            sqlsrv_query($conn, "DELETE FROM RENTALS WHERE rental_id = $rentalid");
            stopJson(409, 'Someone just booked one of these hours. Please pick another time.');
        }

        echo json_encode(['ok' => true, 'message' => 'Rental created for ' . $customer . '.']);
        exit;
    }

    if ($action === 'cancel_rental') {
        $id = (int)($input['id'] ?? 0);
        $result = sqlsrv_query($conn, "SELECT status FROM RENTALS WHERE rental_id = $id AND venue_id = $venueid");
        $rental = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
        if (!$rental || ($rental['status'] !== 'Confirmed' && $rental['status'] !== 'Booked')) {
            stopJson(404, 'Rental not found.');
        }

        sqlsrv_query($conn, "DELETE FROM RENTAL_SLOTS WHERE rental_id = $id");
        sqlsrv_query($conn, "UPDATE RENTALS SET status = 'Cancelled' WHERE rental_id = $id");
        echo json_encode(['ok' => true, 'message' => 'Rental cancelled. The hours are free again.']);
        exit;
    }

    stopJson(400, 'Bad request.');
}

// ==========================================
// 2. HANDLE JSON DATA LOAD (GET ?format=json)
// ==========================================
if (isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    $today = date('Y-m-d');
    $hour = (int)date('G');

    $venues = [];
    $result = sqlsrv_query($conn, "SELECT venue_id, name, city FROM VENUES WHERE manager_id = $userid ORDER BY name");
    while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
        $venues[] = ['id' => $row['venue_id'], 'name' => $row['name'], 'city' => $row['city']];
    }

    $claimable = [];
    $result = sqlsrv_query($conn, "SELECT venue_id, name, city FROM VENUES WHERE manager_id IS NULL ORDER BY city, name");
    while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
        $claimable[] = ['id' => $row['venue_id'], 'name' => $row['name'], 'city' => $row['city']];
    }

    if ($venueid === 0) {
        echo json_encode(['venue' => null, 'venues' => $venues, 'claimable' => $claimable]);
        exit;
    }

    $result = sqlsrv_query($conn, "SELECT name, city, address, phone, setting, rate_min FROM VENUES WHERE venue_id = $venueid");
    $row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);
    $venue = [
        'id' => $venueid,
        'name' => $row['name'],
        'city' => $row['city'],
        'address' => $row['address'],
        'phone' => $row['phone'],
        'setting' => $row['setting'],
        'rate' => $row['rate_min']
    ];

    $courts = [];
    $result = sqlsrv_query($conn, "SELECT court_id, name FROM COURTS WHERE venue_id = $venueid ORDER BY court_id");
    while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
        $courts[] = ['id' => $row['court_id'], 'name' => $row['name']];
    }

    $sql = "SELECT session_id, title, hours, skill, fee, cap,
                   CONVERT(varchar(10), play_date, 23) AS d,
                   CONVERT(varchar(5), start_time, 108) AS tm
            FROM OPENPLAY
            WHERE venue_id = $venueid AND play_date >= '$today'
            ORDER BY play_date, start_time";
    $result = sqlsrv_query($conn, $sql);
    if ($result === false) die(print_r(sqlsrv_errors(), true));
    $list = [];
    while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
        $list[] = $row;
    }

    $sessions = [];
    foreach ($list as $row) {
        $sid = (int)$row['session_id'];
        $roster = [];
        $wait = [];
        $taken = 0;
        $sql = "SELECT g.signup_id, g.user_id, g.slots, g.waitlist, u.fullname
                FROM OPENPLAY_SIGNUPS g JOIN USERS u ON u.user_id = g.user_id
                WHERE g.session_id = $sid
                ORDER BY g.created_at, g.signup_id";
        $result = sqlsrv_query($conn, $sql);
        while ($p = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
            $person = ['signup' => $p['signup_id'], 'name' => $p['fullname'], 'slots' => $p['slots']];
            if ($p['waitlist']) {
                $wait[] = $person;
            } else {
                $roster[] = $person;
                $taken += $p['slots'];
            }
        }

        $sessions[] = [
            'id' => $sid,
            'title' => $row['title'],
            'date' => $row['d'],
            'at' => $row['tm'],
            'hours' => $row['hours'],
            'skill' => $row['skill'],
            'fee' => $row['fee'],
            'cap' => $row['cap'],
            'taken' => $taken,
            'roster' => $roster,
            'wait' => $wait
        ];
    }

    $blocks = [];
    $sql = "SELECT b.block_id, b.start_hour, b.end_hour, b.reason, c.name AS courtname,
                   CONVERT(varchar(10), b.block_date, 23) AS d
            FROM BLOCKED_HOURS b LEFT JOIN COURTS c ON c.court_id = b.court_id
            WHERE b.venue_id = $venueid AND b.block_date >= '$today'
            ORDER BY b.block_date, b.start_hour";
    $result = sqlsrv_query($conn, $sql);
    while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
        $court = ($row['courtname'] != '') ? $row['courtname'] : 'All courts';
        $blocks[] = [
            'id' => $row['block_id'],
            'court' => $court,
            'date' => $row['d'],
            'start' => $row['start_hour'],
            'end' => $row['end_hour'],
            'reason' => $row['reason']
        ];
    }

    $rentals = [];
    $sql = "SELECT r.rental_id, r.receipt_no, r.start_hour, r.hours, r.courts_label, r.amount_total, r.customer_name, u.fullname,
                   CONVERT(varchar(10), r.play_date, 23) AS d
            FROM RENTALS r LEFT JOIN USERS u ON u.user_id = r.user_id
            WHERE r.venue_id = $venueid AND r.status IN ('Confirmed', 'Booked')
              AND (r.play_date > '$today' OR (r.play_date = '$today' AND r.start_hour + r.hours > $hour))
            ORDER BY r.play_date, r.start_hour";
    $result = sqlsrv_query($conn, $sql);
    if ($result === false) die(print_r(sqlsrv_errors(), true));
    while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
        $who = ($row['fullname'] != '') ? $row['fullname'] : ($row['customer_name'] . ' (walk-in)');
        $rentals[] = [
            'id' => $row['rental_id'],
            'receipt' => $row['receipt_no'] ?: ('#' . $row['rental_id']),
            'date' => $row['d'],
            'start' => $row['start_hour'],
            'hours' => $row['hours'],
            'court' => $row['courts_label'],
            'who' => $who,
            'amount' => $row['amount_total']
        ];
    }

    echo json_encode([
        'venue' => $venue,
        'venues' => $venues,
        'claimable' => $claimable,
        'courts' => $courts,
        'sessions' => $sessions,
        'blocks' => $blocks,
        'rentals' => $rentals
    ]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PaddleUp | Manager Dashboard</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Boldonse&family=League+Spartan:wght@700&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="managerstyle.css?v=2">
</head>
<body>

<header class="header">
  <img src="images/paddleuplogo.png" alt="PaddleUp" class="logo">
  <nav class="nav">
    <a href="homepage.php">Home</a>
    <a href="courts.php">Courts</a>
    <a href="openplay.php">Open Play</a>
    <a href="manager.php" class="active">Dashboard</a>
    <a href="logout.php">Log out</a>
  </nav>
</header>

<main class="dashboard">

  <p class="status" id="status" role="status" aria-live="polite"></p>

  <!-- YOUR VENUES -->
  <section class="panel" aria-label="Your venues">
    <header class="section-head">
      <section>
        <p class="eyebrow">Your venues</p>
        <h2>Choose a venue</h2>
      </section>
      <section class="top-actions row">
        <button type="button" class="hero-btn sm" id="newVenueBtn">New venue</button>
        <button type="button" class="btn sm" id="claimBtn">Claim an existing venue</button>
      </section>
    </header>
    <p class="fld" id="venueChooser">
      <label for="venueSelect">You are working on</label>
      <select id="venueSelect"></select>
    </p>
    <p class="empty" id="venueHint"></p>
  </section>

  <section id="venueArea">

  <!-- THE VENUE -->
  <section class="panel profile" aria-label="Venue">
    <figure class="avatar" id="av">V</figure>
    <header class="profile-info">
      <p class="eyebrow">For venue managers</p>
      <h1 id="vName">Your venue</h1>
      <p class="chips">
        <span class="chip" id="chipPlace">—</span>
        <span class="chip" id="chipSetting">—</span>
        <span class="chip" id="chipRate">—</span>
        <span class="chip" id="chipCourts">—</span>
      </p>
    </header>
    <section class="top-actions">
      <button type="button" class="hero-btn" id="editVenueBtn">Edit venue</button>
      <button type="button" class="btn sm" id="addCourtBtn">Add a court</button>
    </section>
  </section>

  <!-- QUICK NUMBERS -->
  <section class="stats" aria-label="Quick numbers">
    <article class="stat"><strong id="stRentals">0</strong><span>Upcoming court rentals</span></article>
    <article class="stat"><strong id="stSessions">0</strong><span>Upcoming open play sessions</span></article>
    <article class="stat"><strong id="stBlocks">0</strong><span>Blocked periods</span></article>
  </section>

  <!-- OPEN PLAY -->
  <section class="panel" aria-label="Open play sessions">
    <header class="section-head">
      <section>
        <p class="eyebrow">Manage</p>
        <h2>Open play sessions</h2>
      </section>
      <button type="button" class="hero-btn sm" id="newSessionBtn">New session</button>
    </header>
    <section id="sessions"></section>
  </section>

  <section class="cols">

    <!-- BLOCK OUT HOURS -->
    <section class="panel" aria-label="Blocked hours">
      <p class="eyebrow">Maintenance and holidays</p>
      <h2>Block out hours</h2>
      <form class="block-form" id="blockForm">
        <p class="fld">
          <label for="bCourt">Court</label>
          <select id="bCourt"></select>
        </p>
        <p class="fld">
          <label for="bDate">Date</label>
          <input type="date" id="bDate" required>
        </p>
        <p class="fld">
          <label for="bStart">Closed from</label>
          <select id="bStart"></select>
        </p>
        <p class="fld">
          <label for="bEnd">Open again at</label>
          <select id="bEnd"></select>
        </p>
        <p class="fld full">
          <label for="bReason">Reason (optional)</label>
          <input type="text" id="bReason" maxlength="100" placeholder="e.g. Floor repair, Christmas Day">
        </p>
        <footer class="full">
          <button type="submit" class="hero-btn sm">Block hours</button>
        </footer>
      </form>
      <section id="blocks"></section>
    </section>

    <!-- COURT RENTALS -->
    <section class="panel" aria-label="Court rentals">
      <header class="section-head">
        <section>
          <p class="eyebrow">Manage</p>
          <h2>Court rentals</h2>
        </section>
        <button type="button" class="hero-btn sm" id="newRentalBtn">New rental</button>
      </header>
      <section id="rentals"></section>
    </section>

  </section>

  </section>

</main>

<!-- VENUE MODAL -->
<aside class="modal" id="venueModal" hidden>
  <form class="modal-box" id="venueForm">
    <h2>Edit venue</h2>
    <label for="vfName">Venue name</label>
    <input type="text" id="vfName" required>
    <label for="vfAddress">Address</label>
    <input type="text" id="vfAddress" required>
    <label for="vfPhone">Contact number</label>
    <input type="text" id="vfPhone" required>
    <label for="vfSetting">Setting</label>
    <select id="vfSetting">
      <option>Indoor</option>
      <option>Outdoor</option>
      <option>Semi-outdoor</option>
    </select>
    <label for="vfRate">Rate per hour in pesos (optional)</label>
    <input type="number" id="vfRate" min="0">
    <footer class="modal-actions">
      <button type="button" class="btn sm" data-close>Cancel</button>
      <button type="submit" class="hero-btn sm">Save</button>
    </footer>
  </form>
</aside>

<!-- OPEN PLAY MODAL -->
<aside class="modal" id="sessionModal" hidden>
  <form class="modal-box" id="sessionForm">
    <h2 id="sessionTitle">New open play session</h2>
    <input type="hidden" id="sfId" value="0">
    <label for="sfTitle">Title</label>
    <input type="text" id="sfTitle" maxlength="120" placeholder="e.g. Night Mixer" required>
    <label for="sfDate">Date</label>
    <input type="date" id="sfDate" required>
    <label for="sfTime">Start time</label>
    <input type="time" id="sfTime" required>
    <label for="sfHours">Length (hours)</label>
    <input type="number" id="sfHours" min="1" max="6" value="2" required>
    <label for="sfSkill">Skill level</label>
    <select id="sfSkill">
      <option>All levels</option>
      <option>Beginner</option>
      <option>Beginner–Intermediate</option>
      <option>Intermediate</option>
      <option>Advanced</option>
    </select>
    <label for="sfFee">Fee per player (pesos)</label>
    <input type="number" id="sfFee" min="0" value="150" required>
    <label for="sfCap">Number of slots</label>
    <input type="number" id="sfCap" min="2" max="100" value="12" required>
    <footer class="modal-actions">
      <button type="button" class="btn sm" data-close>Cancel</button>
      <button type="submit" class="hero-btn sm">Save</button>
    </footer>
  </form>
</aside>

<!-- NEW RENTAL MODAL -->
<aside class="modal" id="rentalModal" hidden>
  <form class="modal-box" id="rentalForm">
    <h2>New court rental</h2>
    <label for="rfCourt">Court</label>
    <select id="rfCourt"></select>
    <label for="rfDate">Date</label>
    <input type="date" id="rfDate" required>
    <label for="rfStart">Start time</label>
    <select id="rfStart"></select>
    <label for="rfHours">Length (hours)</label>
    <select id="rfHours">
      <option value="1">1 hour</option>
      <option value="2">2 hours</option>
      <option value="3">3 hours</option>
      <option value="4">4 hours</option>
    </select>
    <label for="rfEmail">Player email (if the player has an account)</label>
    <input type="email" id="rfEmail" placeholder="player@example.com">
    <label for="rfCustomer">Customer name (for a walk-in)</label>
    <input type="text" id="rfCustomer" maxlength="100" placeholder="e.g. Mang Ben">
    <footer class="modal-actions">
      <button type="button" class="btn sm" data-close>Cancel</button>
      <button type="submit" class="hero-btn sm">Create rental</button>
    </footer>
  </form>
</aside>

<!-- NEW VENUE MODAL -->
<aside class="modal" id="newVenueModal" hidden>
  <form class="modal-box" id="newVenueForm">
    <h2>New venue</h2>
    <label for="nvName">Venue name</label>
    <input type="text" id="nvName" maxlength="120" placeholder="e.g. Smash Hub" required>
    <label for="nvCity">City</label>
    <input type="text" id="nvCity" list="nvCities" placeholder="e.g. Imus" required>
    <datalist id="nvCities">
      <option value="Bacoor"><option value="Dasmariñas"><option value="General Trias"><option value="Imus">
      <option value="Indang"><option value="Kawit"><option value="Silang"><option value="Tagaytay City">
    </datalist>
    <label for="nvAddress">Address</label>
    <input type="text" id="nvAddress" placeholder="Street, barangay, city" required>
    <label for="nvPhone">Contact number</label>
    <input type="text" id="nvPhone" placeholder="0917 123 4567" required>
    <label for="nvSetting">Setting</label>
    <select id="nvSetting">
      <option>Indoor</option>
      <option>Outdoor</option>
      <option>Semi-outdoor</option>
    </select>
    <label for="nvCourts">Number of courts</label>
    <input type="number" id="nvCourts" min="1" max="50" value="2" required>
    <label for="nvRate">Rate per hour in pesos (optional)</label>
    <input type="number" id="nvRate" min="0">
    <footer class="modal-actions">
      <button type="button" class="btn sm" data-close>Cancel</button>
      <button type="submit" class="hero-btn sm">Create venue</button>
    </footer>
  </form>
</aside>

<!-- CLAIM A VENUE MODAL -->
<aside class="modal" id="claimModal" hidden>
  <form class="modal-box" id="claimForm">
    <h2>Claim an existing venue</h2>
    <p class="empty">These venues are listed in PaddleUp but have no manager yet. Claim yours to manage its courts, open play and rentals.</p>
    <label for="claimSelect">Venue</label>
    <select id="claimSelect"></select>
    <footer class="modal-actions">
      <button type="button" class="btn sm" data-close>Cancel</button>
      <button type="submit" class="hero-btn sm">Claim venue</button>
    </footer>
  </form>
</aside>

<script>
var data = {venue: null, venues: [], claimable: [], courts: [], sessions: [], blocks: [], rentals: []};

function $(id){ return document.getElementById(id); }
function esc(s){
  return String(s).replace(/[&<>"]/g, function(c){
    return {"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;"}[c];
  });
}
function todayISO(){
  var d = new Date();
  return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
}
function prettyDate(iso){
  return new Date(iso + "T00:00:00").toLocaleDateString("en-US", {weekday: "short", month: "short", day: "numeric"});
}
function hourLabel(h){ h = h % 24; return (h % 12 === 0 ? 12 : h % 12) + ":00 " + (h < 12 ? "AM" : "PM"); }
function timeLabel(at){
  var p = at.split(":"), h = +p[0];
  return (h % 12 === 0 ? 12 : h % 12) + ":" + p[1] + (h < 12 ? " AM" : " PM");
}
function plural(n, one, many){ return n + " " + (n === 1 ? one : many); }
function say(msg){ $("status").textContent = msg; }

function load(){
  return fetch("manager.php?format=json", {cache: "no-store"}).then(function(r){
    if(r.status === 401){ window.location.href = "login.php?role=manager&next=manager.php"; throw new Error("login"); }
    return r.json().then(function(d){
      if(!r.ok) throw new Error(d.error || "Could not load the dashboard.");
      data = d;
    });
  });
}

function save(body){
  return fetch("manager.php", {
    method: "POST",
    headers: {"Content-Type": "application/json", "X-Requested-With": "PaddleUp"},
    body: JSON.stringify(body)
  }).then(function(r){
    return r.json().then(function(j){
      if(!r.ok) throw new Error(j.error || "Something went wrong.");
      say(j.message || "Saved.");
      return load();
    });
  }).then(draw).catch(function(e){ say(e.message); });
}

function renderVenue(){
  var v = data.venue;
  $("vName").textContent = v.name;
  $("av").textContent = v.name.trim().split(/\s+/).map(function(w){ return w[0]; }).slice(0, 2).join("").toUpperCase();
  $("chipPlace").textContent = v.city + ", Cavite";
  $("chipSetting").textContent = v.setting;
  $("chipRate").textContent = v.rate ? "₱" + Number(v.rate).toLocaleString("en-PH") + " per hour" : "Rate not listed";
  $("chipCourts").textContent = plural(data.courts.length, "court", "courts");
}

function renderStats(){
  $("stRentals").textContent = data.rentals.length;
  $("stSessions").textContent = data.sessions.length;
  $("stBlocks").textContent = data.blocks.length;
}

function renderSessions(){
  var el = $("sessions");
  if(!data.sessions.length){
    el.innerHTML = '<p class="empty">No upcoming open play. Press "New session" to create one.</p>';
    return;
  }
  el.innerHTML = data.sessions.map(function(s){
    var people = s.roster.map(function(p){
      return '<li><span>' + esc(p.name) + (p.slots > 1 ? ' <small>+' + (p.slots - 1) + ' guest/s</small>' : '') +
             '</span><button type="button" class="btn sm" data-remove="' + p.signup + '">Remove</button></li>';
    }).join("") + s.wait.map(function(p){
      return '<li class="wait"><span>' + esc(p.name) + ' <small>(waitlist)</small></span>' +
             '<button type="button" class="btn sm" data-remove="' + p.signup + '">Remove</button></li>';
    }).join("");
    return '<article class="item session" data-id="' + s.id + '"><section>' +
      '<strong>' + esc(s.title) + '</strong>' +
      '<p>' + esc(prettyDate(s.date)) + ' at ' + timeLabel(s.at) + ' · ' + plural(s.hours, "hour", "hours") + ' · ' + esc(s.skill) + ' · ₱' + s.fee + ' per player</p>' +
      '<p>' + s.taken + ' of ' + s.cap + ' slots taken</p>' +
      '<details><summary>Players (' + s.roster.length + ')' + (s.wait.length ? ' and waitlist (' + s.wait.length + ')' : '') + '</summary>' +
      (people ? '<ul class="people">' + people + '</ul>' : '<p class="empty">Nobody joined yet.</p>') + '</details>' +
      '</section><span class="item-actions"><button type="button" class="btn sm" data-edit="' + s.id + '">Edit</button>' +
      '<button type="button" class="btn sm" data-delete="' + s.id + '">Delete</button></span></article>';
  }).join("");
}

function renderBlocks(){
  var el = $("blocks");
  if(!data.blocks.length){
    el.innerHTML = '<p class="empty">No hours are blocked.</p>';
    return;
  }
  el.innerHTML = data.blocks.map(function(b){
    return '<article class="item"><section><strong>' + esc(b.court) + ': ' + hourLabel(b.start) + ' to ' + hourLabel(b.end) + '</strong>' +
           '<p>' + esc(prettyDate(b.date)) + (b.reason ? ' · ' + esc(b.reason) : '') + '</p></section>' +
           '<button type="button" class="btn sm" data-unblock="' + b.id + '">Open again</button></article>';
  }).join("");
}

function renderRentals(){
  var el = $("rentals");
  if(!data.rentals.length){
    el.innerHTML = '<p class="empty">No upcoming rentals.</p>';
    return;
  }
  el.innerHTML = data.rentals.map(function(r){
    return '<article class="item"><section><strong>' + esc(r.court) + ' · ' + hourLabel(r.start) + ' to ' + hourLabel(r.start + r.hours) + '</strong>' +
           '<p>' + esc(prettyDate(r.date)) + ' · ' + esc(r.who) + '</p>' +
           '<p>' + esc(r.receipt) + (r.amount !== null ? ' · ₱' + Number(r.amount).toLocaleString("en-PH") : '') + '</p></section>' +
           '<button type="button" class="btn sm" data-cancel="' + r.id + '">Cancel</button></article>';
  }).join("");
}

function fillSelects(){
  var courtOptions = data.courts.map(function(c){ return '<option value="' + c.id + '">' + esc(c.name) + '</option>'; }).join("");
  $("bCourt").innerHTML = '<option value="0">All courts</option>' + courtOptions;
  $("rfCourt").innerHTML = courtOptions;

  var starts = "", ends = "";
  for(var h = 6; h <= 22; h++){
    if(h <= 21) starts += '<option value="' + h + '">' + hourLabel(h) + '</option>';
    if(h >= 7) ends += '<option value="' + h + '">' + hourLabel(h) + '</option>';
  }
  var keepStart = $("bStart").value, keepEnd = $("bEnd").value, keepRental = $("rfStart").value;
  $("bStart").innerHTML = starts;
  $("bEnd").innerHTML = ends;
  $("rfStart").innerHTML = starts;
  $("bStart").value = keepStart || "6";
  $("bEnd").value = keepEnd || "22";
  $("rfStart").value = keepRental || "16";
}

function renderVenueList(){
  $("venueSelect").innerHTML = data.venues.map(function(v){
    return '<option value="' + v.id + '">' + esc(v.name) + ' (' + esc(v.city) + ')</option>';
  }).join("");
  if(data.venue) $("venueSelect").value = data.venue.id;
  $("venueChooser").hidden = data.venues.length === 0;
  $("claimBtn").disabled = data.claimable.length === 0;
  $("venueHint").textContent = data.venue ? "" :
    "You have no venue yet. Press \"New venue\" to create one, or \"Claim an existing venue\" to manage a venue that is already listed.";
}

function draw(){
  renderVenueList();
  $("venueArea").hidden = !data.venue;
  if(!data.venue) return;
  renderVenue();
  renderStats();
  renderSessions();
  renderBlocks();
  renderRentals();
  fillSelects();
}

function openModal(id){ $(id).hidden = false; }
function closeModals(){
  document.querySelectorAll(".modal").forEach(function(m){ m.hidden = true; });
}
document.querySelectorAll("[data-close]").forEach(function(b){ b.addEventListener("click", closeModals); });
document.querySelectorAll(".modal").forEach(function(m){
  m.addEventListener("click", function(e){ if(e.target === m) closeModals(); });
});
document.addEventListener("keydown", function(e){ if(e.key === "Escape") closeModals(); });

$("venueSelect").addEventListener("change", function(){
  save({action: "switch_venue", id: this.value});
});
$("newVenueBtn").addEventListener("click", function(){ openModal("newVenueModal"); });
$("newVenueForm").addEventListener("submit", function(e){
  e.preventDefault();
  closeModals();
  save({action: "create_venue", name: $("nvName").value, city: $("nvCity").value, address: $("nvAddress").value,
        phone: $("nvPhone").value, setting: $("nvSetting").value, courts: $("nvCourts").value, rate: $("nvRate").value});
});
$("claimBtn").addEventListener("click", function(){
  $("claimSelect").innerHTML = data.claimable.map(function(v){
    return '<option value="' + v.id + '">' + esc(v.name) + ' (' + esc(v.city) + ')</option>';
  }).join("");
  openModal("claimModal");
});
$("claimForm").addEventListener("submit", function(e){
  e.preventDefault();
  closeModals();
  save({action: "claim_venue", id: $("claimSelect").value});
});

$("editVenueBtn").addEventListener("click", function(){
  var v = data.venue;
  $("vfName").value = v.name;
  $("vfAddress").value = v.address || "";
  $("vfPhone").value = v.phone || "";
  $("vfSetting").value = v.setting;
  $("vfRate").value = v.rate || "";
  openModal("venueModal");
});
$("venueForm").addEventListener("submit", function(e){
  e.preventDefault();
  closeModals();
  save({action: "update_venue", name: $("vfName").value, address: $("vfAddress").value,
        phone: $("vfPhone").value, setting: $("vfSetting").value, rate: $("vfRate").value});
});
$("addCourtBtn").addEventListener("click", function(){
  if(confirm("Add one more court to your venue?")) save({action: "add_court"});
});

function openSession(s){
  $("sessionTitle").textContent = s ? "Edit open play session" : "New open play session";
  $("sfId").value = s ? s.id : 0;
  $("sfTitle").value = s ? s.title : "";
  $("sfDate").value = s ? s.date : todayISO();
  $("sfTime").value = s ? s.at : "18:00";
  $("sfHours").value = s ? s.hours : 2;
  $("sfSkill").value = s ? s.skill : "All levels";
  $("sfFee").value = s ? s.fee : 150;
  $("sfCap").value = s ? s.cap : 12;
  openModal("sessionModal");
}
$("newSessionBtn").addEventListener("click", function(){ openSession(null); });
$("sessionForm").addEventListener("submit", function(e){
  e.preventDefault();
  closeModals();
  save({action: "save_session", id: $("sfId").value, title: $("sfTitle").value, date: $("sfDate").value,
        time: $("sfTime").value, hours: $("sfHours").value, skill: $("sfSkill").value,
        fee: $("sfFee").value, cap: $("sfCap").value});
});
$("sessions").addEventListener("click", function(e){
  var b = e.target.closest("button");
  if(!b) return;
  if(b.dataset.edit){
    var s = data.sessions.filter(function(x){ return x.id === +b.dataset.edit; })[0];
    openSession(s);
  } else if(b.dataset.delete){
    if(confirm("Delete this session? The players who joined will lose their slots.")) save({action: "delete_session", id: b.dataset.delete});
  } else if(b.dataset.remove){
    if(confirm("Remove this player from the session?")) save({action: "remove_player", signup: b.dataset.remove});
  }
});

$("blockForm").addEventListener("submit", function(e){
  e.preventDefault();
  save({action: "add_block", court: $("bCourt").value, date: $("bDate").value,
        start: $("bStart").value, end: $("bEnd").value, reason: $("bReason").value})
    .then(function(){ $("bReason").value = ""; });
});
$("blocks").addEventListener("click", function(e){
  var b = e.target.closest("[data-unblock]");
  if(b && confirm("Open these hours again?")) save({action: "delete_block", id: b.dataset.unblock});
});

$("newRentalBtn").addEventListener("click", function(){
  $("rfDate").value = todayISO();
  $("rfEmail").value = "";
  $("rfCustomer").value = "";
  openModal("rentalModal");
});
$("rentalForm").addEventListener("submit", function(e){
  e.preventDefault();
  closeModals();
  save({action: "create_rental", court: $("rfCourt").value, date: $("rfDate").value, start: $("rfStart").value,
        hours: $("rfHours").value, email: $("rfEmail").value, customer: $("rfCustomer").value});
});
$("rentals").addEventListener("click", function(e){
  var b = e.target.closest("[data-cancel]");
  if(b && confirm("Cancel this rental? The hours will be free again.")) save({action: "cancel_rental", id: b.dataset.cancel});
});

$("bDate").value = todayISO();
$("bDate").min = todayISO();
load().then(draw).catch(function(e){
  if(e.message !== "login") $("status").textContent = e.message;
});
</script>
</body>
</html>