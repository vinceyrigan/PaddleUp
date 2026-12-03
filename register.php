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

// Redirect if already logged in
if (isset($_SESSION['user_id'])) {
    $sessRole = $_SESSION['role'] ?? 'player';
    header("Location: " . ($sessRole === 'manager' ? 'manager.php' : 'overview.php'));
    exit;
}

// Ensure VENUES.photo column exists
sqlsrv_query($conn, "IF COL_LENGTH('VENUES', 'photo') IS NULL ALTER TABLE VENUES ADD photo NVARCHAR(255) NULL");

$role = (($_GET['role'] ?? $_POST['role'] ?? 'player') === 'manager') ? 'manager' : 'player';
$next = trim((string)($_GET['next'] ?? $_POST['next'] ?? ''));
if ($next !== '' && (strpos($next, 'http') === 0 || strpos($next, '//') === 0)) {
    $next = '';
}

$error = '';

// Sticky form values
$fullname   = trim((string)($_POST['fullname'] ?? ''));
$email      = trim((string)($_POST['email'] ?? ''));
$skill      = trim((string)($_POST['skill'] ?? 'Beginner'));
$venueName  = trim((string)($_POST['venue_name'] ?? ''));
$city       = trim((string)($_POST['city'] ?? 'Imus'));
$address    = trim((string)($_POST['address'] ?? ''));
$phone      = trim((string)($_POST['phone'] ?? ''));
$setting    = trim((string)($_POST['setting'] ?? 'Indoor'));
$rate       = (int)($_POST['rate'] ?? 350);
$courtCount = (int)($_POST['court_count'] ?? 2);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string)($_POST['password'] ?? '');
    $confirm  = (string)($_POST['confirm_password'] ?? '');

    if ($fullname === '' || $email === '' || $password === '') {
        $error = 'Please fill in your full name, email, and password.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } elseif ($role === 'manager' && ($venueName === '' || $city === '' || $address === '')) {
        $error = 'Please complete your venue name, city, and street address.';
    } elseif ($role === 'manager' && ($rate < 50 || $courtCount < 1 || $courtCount > 20)) {
        $error = 'Please enter a valid hourly rate (minimum ₱50) and 1–20 courts.';
    } else {
        $emailSql = str_replace("'", "''", $email);
        $checkRes = sqlsrv_query($conn, "SELECT user_id FROM USERS WHERE email = '$emailSql'");
        if ($checkRes && sqlsrv_fetch_array($checkRes, SQLSRV_FETCH_ASSOC)) {
            $error = 'An account with that email already exists.';
        } else {
            // Handle optional manager court photo upload
            $photoPathSql = "NULL";
            if ($role === 'manager' && isset($_FILES['venue_photo']) && $_FILES['venue_photo']['error'] !== UPLOAD_ERR_NO_FILE) {
                if ($_FILES['venue_photo']['error'] !== UPLOAD_ERR_OK) {
                    $error = 'There was a problem uploading your court photo. Please try a smaller JPG, PNG, or WEBP image.';
                } else {
                    $allowed = ['jpg', 'jpeg', 'png', 'webp'];
                    $ext = strtolower(pathinfo($_FILES['venue_photo']['name'], PATHINFO_EXTENSION));
                    if (!in_array($ext, $allowed)) {
                        $error = 'Court photo must be a JPG, PNG, or WEBP file.';
                    } else {
                        $uploadDir = __DIR__ . '/images/venues';
                        if (!is_dir($uploadDir)) {
                            mkdir($uploadDir, 0777, true);
                        }
                        $fileName = 'venue_' . time() . '_' . mt_rand(100, 999) . '.' . $ext;
                        if (move_uploaded_file($_FILES['venue_photo']['tmp_name'], $uploadDir . '/' . $fileName)) {
                            $relPath = str_replace("'", "''", 'images/venues/' . $fileName);
                            $photoPathSql = "'$relPath'";
                        } else {
                            $error = 'Could not save the uploaded court photo to images/venues/.';
                        }
                    }
                }
            }

            if ($error === '') {
                $nameSql = str_replace("'", "''", $fullname);
                $hashSql = str_replace("'", "''", password_hash($password, PASSWORD_DEFAULT));
                $skillSql = ($role === 'player') ? ("'" . str_replace("'", "''", $skill) . "'") : "NULL";

                $insUser = "INSERT INTO USERS (role, fullname, email, password_hash, skill)
                            VALUES ('$role', '$nameSql', '$emailSql', '$hashSql', $skillSql)";
                $uStmt = sqlsrv_query($conn, $insUser);

                if ($uStmt === false) {
                    $error = 'Could not create your account. Please try again.';
                } else {
                    $idRow = sqlsrv_fetch_array(
                        sqlsrv_query($conn, "SELECT user_id FROM USERS WHERE email = '$emailSql'"),
                        SQLSRV_FETCH_ASSOC
                    );
                    $newUserId = (int)$idRow['user_id'];

                    if ($role === 'manager') {
                        $vNameSql   = str_replace("'", "''", $venueName);
                        $citySql    = str_replace("'", "''", $city);
                        $addrSql    = str_replace("'", "''", $address);
                        $phoneSql   = str_replace("'", "''", $phone);
                        $settingSql = in_array($setting, ['Indoor', 'Outdoor', 'Semi-outdoor']) ? $setting : 'Indoor';

                        $insVenue = "INSERT INTO VENUES (manager_id, name, city, address, phone, setting, rate_min, rate_max, photo)
                                     VALUES ($newUserId, '$vNameSql', '$citySql', '$addrSql', '$phoneSql', '$settingSql', $rate, $rate, $photoPathSql)";
                        $vStmt = sqlsrv_query($conn, $insVenue);

                        if ($vStmt !== false) {
                            $vRow = sqlsrv_fetch_array(
                                sqlsrv_query($conn, "SELECT MAX(venue_id) AS vid FROM VENUES WHERE manager_id = $newUserId"),
                                SQLSRV_FETCH_ASSOC
                            );
                            $newVenueId = (int)$vRow['vid'];

                            for ($i = 1; $i <= $courtCount; $i++) {
                                sqlsrv_query($conn, "INSERT INTO COURTS (venue_id, name) VALUES ($newVenueId, 'Court $i')");
                            }
                        }
                    }

                    $_SESSION['user_id'] = $newUserId;
                    $_SESSION['fullname'] = $fullname;
                    $_SESSION['role'] = $role;

                    if ($next !== '') {
                        header("Location: $next");
                    } elseif ($role === 'manager') {
                        header("Location: manager.php");
                    } else {
                        header("Location: overview.php");
                    }
                    exit;
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>PaddleUp | Create Account</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Boldonse&family=League+Spartan:wght@600;700;800&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="homepagestyle.css?v=2">
<link rel="stylesheet" href="registerstyle.css?v=2">
<style>
  .role-switch {
    display: flex;
    gap: 10px;
    margin-bottom: 24px;
  }
  .role-pill {
    flex: 1;
    text-align: center;
    padding: 10px 16px;
    border-radius: 50px;
    font-family: 'League Spartan', 'Poppins', sans-serif;
    font-weight: 700;
    font-size: 16px;
    text-decoration: none;
    color: #f3ead9;
    background-color: rgba(243, 234, 217, 0.12);
    border: 2px solid rgba(243, 234, 217, 0.25);
    transition: background-color 0.2s, border-color 0.2s, color 0.2s;
  }
  .role-pill.active,
  .role-pill:hover {
    background-color: #ff7a1a;
    border-color: #ff7a1a;
    color: #f3ead9;
  }
</style>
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
    <a href="login.php">Log in</a>
  </nav>
</header>

<main class="register-page">
  <section class="register-card">
    <h1 class="register-title">Create Account</h1>
    <p class="register-sub">Join PaddleUp as a Cavite pickleball player or register your court venue.</p>

    <div class="role-switch">
      <a href="register.php?role=player<?= $next !== '' ? '&next=' . urlencode($next) : '' ?>"
         class="role-pill<?= $role === 'player' ? ' active' : '' ?>">
        Player
      </a>
      <a href="register.php?role=manager<?= $next !== '' ? '&next=' . urlencode($next) : '' ?>"
         class="role-pill<?= $role === 'manager' ? ' active' : '' ?>">
        Venue Manager
      </a>
    </div>

    <?php if ($error !== '') { ?>
      <p class="form-error" role="alert"><?= h($error) ?></p>
    <?php } ?>

    <form method="post" action="register.php?role=<?= h($role) ?>" enctype="multipart/form-data">
      <input type="hidden" name="role" value="<?= h($role) ?>">
      <?php if ($next !== '') { ?>
        <input type="hidden" name="next" value="<?= h($next) ?>">
      <?php } ?>

      <fieldset>
        <legend>Account Details</legend>

        <div class="field">
          <label for="fullname">Full Name</label>
          <input type="text" id="fullname" name="fullname" value="<?= h($fullname) ?>" placeholder="e.g. Vince Yrigan" required>
        </div>

        <div class="field">
          <label for="email">Email Address</label>
          <input type="email" id="email" name="email" value="<?= h($email) ?>" placeholder="you@example.com" required>
        </div>

        <div class="field-row">
          <div class="field">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" placeholder="Min. 6 characters" required>
          </div>
          <div class="field">
            <label for="confirm_password">Confirm Password</label>
            <input type="password" id="confirm_password" name="confirm_password" placeholder="Re-enter password" required>
          </div>
        </div>
      </fieldset>

      <?php if ($role === 'player') { ?>

        <fieldset id="playerFields">
          <legend>Player Profile</legend>
          <div class="field">
            <label for="skill">Skill Level</label>
            <select id="skill" name="skill">
              <?php foreach (['Beginner', 'Intermediate', 'Advanced'] as $lvl) { ?>
                <option value="<?= h($lvl) ?>" <?= $skill === $lvl ? 'selected' : '' ?>><?= h($lvl) ?></option>
              <?php } ?>
            </select>
          </div>
        </fieldset>

      <?php } else { ?>

        <fieldset id="managerFields">
          <legend>Court &amp; Venue Details</legend>

          <div class="field">
            <label for="venue_name">Venue / Club Name</label>
            <input type="text" id="venue_name" name="venue_name" value="<?= h($venueName) ?>" placeholder="e.g. Imus Pickleball Hub" required>
          </div>

          <div class="field-row">
            <div class="field">
              <label for="city">City in Cavite</label>
              <select id="city" name="city">
                <?php
                $caviteCities = ['Imus', 'Dasmariñas', 'Bacoor', 'Tagaytay City', 'General Trias', 'Silang', 'Trece Martires', 'Kawit', 'Tanza', 'Carmona'];
                foreach ($caviteCities as $cOpt) {
                ?>
                  <option value="<?= h($cOpt) ?>" <?= $city === $cOpt ? 'selected' : '' ?>><?= h($cOpt) ?></option>
                <?php } ?>
              </select>
            </div>

            <div class="field">
              <label for="setting">Court Setting</label>
              <select id="setting" name="setting">
                <?php foreach (['Indoor', 'Outdoor', 'Semi-outdoor'] as $sOpt) { ?>
                  <option value="<?= h($sOpt) ?>" <?= $setting === $sOpt ? 'selected' : '' ?>><?= h($sOpt) ?></option>
                <?php } ?>
              </select>
            </div>
          </div>

          <div class="field">
            <label for="address">Complete Street Address</label>
            <input type="text" id="address" name="address" value="<?= h($address) ?>" placeholder="e.g. Aguinaldo Hwy, Tanzang Luma V, Imus, Cavite" required>
          </div>

          <div class="field">
            <label for="phone">Contact Number</label>
            <input type="text" id="phone" name="phone" value="<?= h($phone) ?>" placeholder="e.g. 0917 555 1234">
          </div>

          <div class="field-row">
            <div class="field">
              <label for="rate">Hourly Rate (₱)</label>
              <input type="number" id="rate" name="rate" min="50" step="10" value="<?= (int)$rate ?>" required>
            </div>
            <div class="field">
              <label for="court_count">Number of Courts</label>
              <input type="number" id="court_count" name="court_count" min="1" max="20" value="<?= (int)$courtCount ?>" required>
            </div>
          </div>

          <div class="field">
            <label for="venue_photo">Court / Venue Photo</label>
            <input type="file" id="venue_photo" name="venue_photo" accept=".jpg,.jpeg,.png,.webp">
          </div>
        </fieldset>

      <?php } ?>

      <button type="submit" class="register-btn">
        <?= $role === 'manager' ? 'Register Venue & Continue' : 'Create Player Account' ?>
      </button>
    </form>

    <a href="login.php?role=<?= h($role) ?>" class="register-link">Already have an account? Log in</a>
  </section>
</main>

</body>
</html>