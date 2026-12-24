<?php
// A small website in plain PHP. Only for trying on your own computer: anyone can log in with any name.
require __DIR__ . '/../vendor/autoload.php';
session_start();
$rtc = new Sait\Rtc\Rtc(require __DIR__ . '/rtc.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['logout'])) {
        $rtc->disconnect($_SESSION['name'] ?? '');
        $_SESSION = [];
    } elseif (is_string($_POST['name'] ?? null) && trim($_POST['name']) !== '') {
        session_regenerate_id(true);
        $_SESSION['name'] = mb_substr(trim($_POST['name']), 0, 40);
    }
    header('Location: ./');
    exit;
}
$name = $_SESSION['name'] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>sait/rtc demo</title>
  <style>
    body { margin: 0; font: 16px/1.5 system-ui, sans-serif; color: #1c2733; background: #f3f5f8; }
    body > header, main { max-width: 1100px; margin: auto; padding: 16px; }
    body > header { display: flex; gap: 12px; align-items: center; justify-content: space-between; }
    h1 { font-size: 20px; margin: 0; }
    h2 { font-size: 16px; }
    main { display: grid; gap: 24px; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); }
    main > form input, body > header button, main > form button { font: inherit; padding: 8px 12px; }
  </style>
</head>
<body>
<header>
  <h1>sait/rtc demo</h1>
  <?php if ($name !== null): ?>
    <form method="post"><?= htmlspecialchars($name) ?> <button name="logout">Log out</button></form>
  <?php endif ?>
</header>
<main>
  <?php if ($name === null): ?>
    <form method="post"><label>Your name <input name="name" required maxlength="40"></label> <button>Start</button></form>
  <?php else: ?>
    <section><h2>Video call</h2><div id="call"></div></section>
    <section><h2>Chat</h2><div id="chat"></div></section>
    <?= $rtc->scripts('token.php') ?>
    <script>
      new Realtime.VideoCall({ container: '#call' });
      new Realtime.Chat({ container: '#chat' });
    </script>
  <?php endif ?>
</main>
</body>
</html>
