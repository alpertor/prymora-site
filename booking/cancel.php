<?php
declare(strict_types=1);
define('PRY_BOOKING', 1);
require __DIR__ . '/lib.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com");

$t = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$b = booking_by_token($t);
$state = 'ask';
if (!$b) {
    $state = 'missing';
} elseif ($b['status'] !== 'confirmed') {
    $state = 'already';
} elseif (new DateTimeImmutable($b['start_utc'], utc()) < new DateTimeImmutable('now', utc())) {
    $state = 'past';
} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    cancel_booking($b, 'visitor');
    $state = 'done';
}
$vtz = $b['visitor_tz'] ?? null;
$when = $b ? fmt_local($b['start_utc'], 'l j F Y, H:i', $vtz) . ' (' . tz_label($vtz) . ')' : '';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Cancel demo — Prymora®</title>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@800&family=Barlow:wght@400;600;700&display=swap" rel="stylesheet">
<style>
body{margin:0;background:#F6F5F1;color:#1C1D1F;font-family:Barlow,sans-serif}
.bar{height:10px;background:repeating-linear-gradient(135deg,#F2A900 0 18px,#1C1D1F 18px 36px)}
main{max-width:640px;margin:0 auto;padding:72px 24px}
h1{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:56px;line-height:.95;text-transform:uppercase;margin:0 0 20px}
p{font-size:19px;line-height:1.55;color:#44474C}
button,a.btn{display:inline-flex;align-items:center;min-height:48px;padding:0 26px;font:700 17px Barlow,sans-serif;border:2px solid #1C1D1F;background:#F2A900;color:#1C1D1F;text-decoration:none;cursor:pointer}
a.alt{background:#FFFFFF;margin-left:10px}
</style>
</head>
<body>
<div class="bar" aria-hidden="true"></div>
<main>
<?php if ($state === 'ask'): ?>
  <h1>Cancel your demo?</h1>
  <p>Your Prymora demo is booked for <strong><?= h($when) ?></strong>.</p>
  <form method="post"><input type="hidden" name="t" value="<?= h($t) ?>">
    <button type="submit">Yes, cancel the demo</button><a class="btn alt" href="/">Keep it</a>
  </form>
<?php elseif ($state === 'done'): ?>
  <h1>Demo cancelled</h1>
  <p>Your demo on <?= h($when) ?> has been cancelled, and Haluk has been told. You'll receive a confirmation email.</p>
  <p><a class="btn" href="/#demo">Book another time</a></p>
<?php elseif ($state === 'already'): ?>
  <h1>Already cancelled</h1>
  <p>This demo was already cancelled.</p><p><a class="btn" href="/#demo">Book another time</a></p>
<?php elseif ($state === 'past'): ?>
  <h1>This demo has passed</h1>
  <p>To arrange another, <a href="/#demo">book a new time</a>.</p>
<?php else: ?>
  <h1>Link not found</h1>
  <p>This cancellation link is not valid. Please email <a href="mailto:haluk.enginar@prymora.tech">haluk.enginar@prymora.tech</a>.</p>
<?php endif; ?>
</main>
</body>
</html>
