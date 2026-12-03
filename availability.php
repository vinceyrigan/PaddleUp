<?php
// Variables for the database
$serverName = "LAPTOP-7T6JPRCH\SQLEXPRESS";
$connectionOptions = [
    "Database" => "PaddleUp",
    "uid" => "",
    "PWD" => "",
    "CharacterSet" => "UTF-8"
];

// Connection to the Database
$conn = sqlsrv_connect($serverName,$connectionOptions);
if ($conn === false) {
    die(print_r(sqlsrv_errors(), true));
}

function stop($code,$message) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => $message]);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$today = date('Y-m-d');$nowhour = (int)date('G');

$venueid = 0;
if (isset($_GET['venue'])) {
    $venueid = (int)$_GET['venue'];
}
$date =$today;
if (isset($_GET['date'])) {
    $date = (string)$_GET['date'];
}

$parts = explode('-',$date);
if (count($parts) != 3 \vert{}\vert{} !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
    stop(400, 'Invalid date.');
}

// 1. Courts of this venue
$courts = [];$sql = "SELECT court_id, name FROM COURTS WHERE venue_id = $venueid ORDER BY court_id";
$result = sqlsrv_query($conn,$sql);
if ($result === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
    $courts[] =$row;
}
if (count($courts) == 0) {
    stop(404, 'Venue not found.');
}

// 2. Booked hours on this date
$booked = [];$sql = "SELECT court_id, start_hour FROM RENTAL_SLOTS
        WHERE play_date = '$date' AND court_id IN (SELECT court_id FROM COURTS WHERE venue_id =$venueid)";
$result = sqlsrv_query($conn,$sql);
if ($result === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {$booked[$row['court_id'] . '-' .$row['start_hour']] = true;
}

// 3. Blocked hours on this date
$blocks = [];$sql = "SELECT court_id, start_hour, end_hour, reason FROM BLOCKED_HOURS
        WHERE venue_id = $venueid AND block_date = '$date'";
$result = sqlsrv_query($conn,$sql);
if ($result === false) {
    die(print_r(sqlsrv_errors(), true));
}
while ($row = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC)) {
    $blocks[] =$row;
}

// 4. Evaluate each hour (6 AM to 9 PM) per court
$hours = [6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 18, 19, 20, 21];$courtlist = [];
foreach ($courts as $court) {$slots = [];
    foreach ($hours as $hour) {$slot = ['s' => 'free'];

        if ($date < $today \vert{}\vert{} ($date == $today &&$hour <= $nowhour)) {$slot = ['s' => 'blocked', 'why' => 'Time has passed'];
        } else {
            foreach ($blocks as$b) {
                if (($b['court_id'] === null \vert{}\vert{}$b['court_id'] == $court['court_id']) &&$hour >= $b['start_hour'] &&$hour < $b['end_hour']) {$slot = ['s' => 'blocked', 'why' => 'Closed by venue'];
                    if ($b['reason'] != '') {
                        $slot['why'] =$b['reason'];
                    }
                }
            }
            if ($slot['s'] == 'free' && isset($booked[$court['court_id'] . '-' . $hour])) {$slot = ['s' => 'booked'];
            }
        }
        $slots[] =$slot;
    }
    $courtlist[] = ['id' =>$court['court_id'], 'name' => $court['name'], 'slots' =>$slots];
}

echo json_encode(['hours' => $hours, 'courts' =>$courtlist]);