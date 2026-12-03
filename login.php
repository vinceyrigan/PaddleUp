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

$errorMsg = '';
$selectedRole = isset($_GET['role']) && $_GET['role'] === 'manager' ? 'manager' : (isset($_GET['role']) && $_GET['role'] === 'player' ? 'player' : '');
$nextUrl = isset($_GET['next']) ? (string)$_GET['next'] : '';
if (!preg_match('/^[A-Za-z0-9_\-]+\.(html|php)(\?[A-Za-z0-9_=&,.%\-]*)?$/', $nextUrl)) {
    $nextUrl = '';
}
if (isset($_GET['error'])) {
    $errorMsg = "Incorrect email or password. Please try again.";
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $role = isset($_POST['role']) && $_POST['role'] === 'manager' ? 'manager' : 'player';
    $selectedRole = $role;
    $email = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $next = $_POST['next'] ?? '';

    if (!preg_match('/^[A-Za-z0-9_\-]+\.(html|php)(\?[A-Za-z0-9_=&,.%\-]*)?$/', $next)) {
        $next = '';
    }
    $nextUrl = $next;

    $emailSql = str_replace("'", "''", $email);
    $sql = "SELECT user_id, fullname, password_hash FROM USERS WHERE email = '$emailSql' AND role = '$role'";
    $result = sqlsrv_query($conn, $sql);
    if ($result === false) {
        die(print_r(sqlsrv_errors(), true));
    }
    $account = sqlsrv_fetch_array($result, SQLSRV_FETCH_ASSOC);

    if ($account === null || !password_verify($password, $account['password_hash'])) {
        $errorMsg = "Incorrect email or password. Please try again.";
    } else {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $account['user_id'];
        $_SESSION['role'] = $role;
        $_SESSION['name'] = $account['fullname'];

        if ($next != '') {
            header("Location: $next");
        } elseif ($role == 'player') {
            header("Location: overview.php");
        } else {
            header("Location: manager.php");
        }
        exit;
    }
}

$nextQuery = $nextUrl !== '' ? '&next=' . urlencode($nextUrl) : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Log in | PaddleUp</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Boldonse&family=Poppins:wght@400;600&family=League+Spartan:wght@500;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="homepagestyle.css?v=4">
  <link rel="stylesheet" href="loginstyle.css?v=2">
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
      <a href="homepage.php" class="nav-link">Home</a>
      <a href="courts.php" class="nav-link">Courts</a>
      <a href="openplay.php" class="nav-link">Open Play</a>
    </nav>
  </header>

  <main class="register-page">

    <?php if ($selectedRole === '') { ?>
      <!-- STEP 1: PICK YOUR SIDE -->
      <section class="two-ways">
        <header class="two-ways-head">
          <h1>Welcome back.<br>Pick your side.</h1>
          <p>Managing a venue, or here to play? Log in to your side of PaddleUp.</p>
        </header>

        <section class="two-ways-grid">
          <article class="way-card way-manager">
            <span class="way-ghost" aria-hidden="true">RUN</span>
            <section class="way-body">
              <p class="way-label">For venue managers</p>
              <h2>Venue Managers</h2>
              <p class="way-text">Pick up where you left off. Manage court rentals, open play sessions, and blocked hours.</p>
            </section>
            <footer class="way-actions">
              <a href="login.php?role=manager<?= $nextQuery ?>" class="way-btn" style="text-decoration:none;text-align:center;">Log in as manager &rarr;</a>
              <a href="register.php?role=manager" class="way-link">New venue? Register here</a>
            </footer>
          </article>

          <article class="way-card way-player">
            <span class="way-ghost" aria-hidden="true">PLAY</span>
            <section class="way-body">
              <p class="way-label">For players</p>
              <h2>Players</h2>
              <p class="way-text">Check your bookings, join open play, and view your history.</p>
            </section>
            <footer class="way-actions">
              <a href="login.php?role=player<?= $nextQuery ?>" class="way-btn way-btn-orange" style="text-decoration:none;text-align:center;">Log in as player &rarr;</a>
              <a href="register.php?role=player" class="way-link">New here? Create an account</a>
            </footer>
          </article>
        </section>
      </section>
    <?php } else { ?>
      <!-- STEP 2: THE FORM -->
      <section class="register-card login-card">
        <a href="login.php<?= $nextUrl !== '' ? '?next=' . urlencode($nextUrl) : '' ?>" class="back-btn" style="text-decoration:none;">&larr; Change role</a>

        <h1 class="register-title">Welcome back</h1>
        <p class="register-sub">
          Logging in as <?= $selectedRole === 'manager' ? 'a Venue Manager' : 'a Player' ?><?= $nextUrl !== '' ? '. Log in to continue.' : '' ?>
        </p>

        <form action="login.php" method="post">
          <input type="hidden" name="role" value="<?= htmlspecialchars($selectedRole) ?>">
          <input type="hidden" name="next" value="<?= htmlspecialchars($nextUrl) ?>">

          <fieldset>
            <legend>Your account</legend>
            <p class="field">
              <label for="email">Email</label>
              <input type="email" id="email" name="email" placeholder="you@example.com" autocomplete="email" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
            </p>
            <p class="field">
              <label for="password">Password</label>
              <input type="password" id="password" name="password" placeholder="Enter your password" autocomplete="current-password" required>
            </p>
          </fieldset>

          <?php if ($errorMsg !== '') { ?>
            <p class="form-error" role="alert"><?= htmlspecialchars($errorMsg) ?></p>
          <?php } ?>

          <footer>
            <button type="submit" class="register-btn">Log in</button>
          </footer>
        </form>

        <a href="register.php" class="register-link">New to PaddleUp? Create an account</a>
      </section>
    <?php } ?>

  </main>

</body>
</html>