<?php
declare(strict_types=1);
define('PRY_BOOKING', 1);
require dirname(__DIR__) . '/booking/lib.php';

// Prymora demo bookings — admin. Sign-in is by a one-time link emailed to an admin address.

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Robots-Tag: noindex');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src https://fonts.gstatic.com; form-action 'self'");

session_name('pry_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/admin/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Strict']);
session_start();

$c = cfg();
$self = strtok($_SERVER['REQUEST_URI'] ?? '/admin/', '?');
$flash = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
$days = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

function go(string $to, ?string $msg = null): never { if ($msg) $_SESSION['flash'] = $msg; header("Location: $to"); exit; }
function is_admin(): bool { return !empty($_SESSION['admin']) && ($_SESSION['exp'] ?? 0) > time(); }
function csrf(): string { return $_SESSION['csrf'] ??= token(); }
function csrf_ok(): bool { return hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? '')); }
function valid_hm(string $s): bool { return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $s); }

// --- Sign-in link -----------------------------------------------------------
if (isset($_GET['login'])) {
    $hash = hash('sha256', (string)$_GET['login']);
    $q = db()->prepare('SELECT email FROM logins WHERE token_hash = ? AND expires > ?');
    $q->execute([$hash, time()]);
    $email = $q->fetchColumn();
    db()->prepare('DELETE FROM logins WHERE token_hash = ? OR expires < ?')->execute([$hash, time()]);
    if ($email) {
        session_regenerate_id(true);
        $_SESSION['admin'] = $email; $_SESSION['exp'] = time() + 12 * 3600;
        go($self, 'Signed in.');
    }
    go($self, 'That sign-in link has expired or was already used. Request a new one.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'request_link') {
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if (rate_ok('login', 5, 3600) && in_array($email, array_map('strtolower', $c['admin_emails']), true)) {
        $t = token();
        db()->prepare('INSERT INTO logins (token_hash, email, expires) VALUES (?, ?, ?)')->execute([hash('sha256', $t), $email, time() + 900]);
        send_mail($email, 'Your Prymora admin sign-in link',
            "Sign in to manage Prymora demo bookings:\n\n{$c['site_url']}/admin/?login=$t\n\nThe link works once and expires in 15 minutes. If you did not ask for it, ignore this email.");
    }
    go($self, 'If that address is an admin address, a sign-in link is on its way. It expires in 15 minutes.');
}

// --- Admin actions -----------------------------------------------------------
if (is_admin() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!csrf_ok()) go($self, 'Session expired. Please try again.');
    $do = (string)($_POST['do'] ?? '');
    $pdo = db();
    if ($do === 'logout') { session_destroy(); go($self); }
    if ($do === 'cancel') {
        $q = $pdo->prepare("SELECT * FROM bookings WHERE id = ? AND status = 'confirmed'");
        $q->execute([(int)($_POST['id'] ?? 0)]);
        if ($b = $q->fetch()) { cancel_booking($b, 'admin'); go($self, 'Demo cancelled. The visitor has been emailed.'); }
        go($self);
    }
    if ($do === 'hours') {
        $rows = [];
        foreach ($days as $n => $_) {
            for ($i = 0; $i < 2; $i++) {
                $s = (string)($_POST["s{$n}_$i"] ?? ''); $e = (string)($_POST["e{$n}_$i"] ?? '');
                if ($s === '' && $e === '') continue;
                if (!valid_hm($s) || !valid_hm($e) || $s >= $e) go($self, "Check the hours for {$days[$n]}: start must be before end.");
                $rows[] = [$n, $s, $e];
            }
        }
        $pdo->exec('DELETE FROM hours');
        $ins = $pdo->prepare('INSERT INTO hours (weekday, start_hm, end_hm) VALUES (?, ?, ?)');
        foreach ($rows as $r) $ins->execute($r);
        go($self, 'Weekly hours saved.');
    }
    if ($do === 'settings') {
        $lim = ['duration_min' => [15, 180], 'buffer_min' => [0, 120], 'notice_hours' => [0, 336], 'horizon_days' => [1, 180]];
        foreach ($lim as $k => [$lo, $hi]) {
            $v = filter_var($_POST[$k] ?? '', FILTER_VALIDATE_INT);
            if ($v === false || $v < $lo || $v > $hi) go($self, 'Please check the demo settings.');
            set_setting($k, $v);
        }
        go($self, 'Demo settings saved.');
    }
    if ($do === 'block') {
        $from = (string)($_POST['from'] ?? ''); $to = (string)($_POST['to'] ?? '') ?: $from;
        $note = trim(mb_substr((string)($_POST['note'] ?? ''), 0, 120));
        $f = DateTimeImmutable::createFromFormat('!Y-m-d', $from, tz()); $t = DateTimeImmutable::createFromFormat('!Y-m-d', $to, tz());
        if (!$f || !$t || $t < $f || $f->diff($t)->days > 366) go($self, 'Please choose valid dates.');
        $ins = $pdo->prepare('INSERT INTO blocked (day, note) VALUES (?, ?)');
        $del = $pdo->prepare('DELETE FROM blocked WHERE day = ?');
        for ($d = $f; $d <= $t; $d = $d->modify('+1 day')) { $del->execute([$d->format('Y-m-d')]); $ins->execute([$d->format('Y-m-d'), $note ?: null]); }
        go($self, 'Days blocked.');
    }
    if ($do === 'unblock') {
        $pdo->prepare('DELETE FROM blocked WHERE day = ?')->execute([(string)($_POST['day'] ?? '')]);
        go($self, 'Day reopened.');
    }
    go($self);
}

$upcoming = [];
$hoursByDay = [];
if (is_admin()) {
    $q = db()->prepare("SELECT * FROM bookings WHERE status = 'confirmed' AND end_utc >= ? ORDER BY start_utc");
    $q->execute([gmdate('Y-m-d H:i:s')]);
    $upcoming = $q->fetchAll();
    foreach (weekly_hours() as $r) $hoursByDay[(int)$r['weekday']][] = $r;
    $blocked = array_filter(blocked_days(), fn($r) => $r['day'] >= (new DateTimeImmutable('now', tz()))->format('Y-m-d'));
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Demo bookings — Prymora® admin</title>
<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800&family=Barlow:wght@400;600;700&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}
body{margin:0;background:#F6F5F1;color:#1C1D1F;font-family:Barlow,sans-serif;font-size:16px}
.bar{height:10px;background:repeating-linear-gradient(135deg,#F2A900 0 18px,#1C1D1F 18px 36px)}
header{display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;padding:18px 24px;border-bottom:2px solid #1C1D1F;max-width:1180px;margin:0 auto}
.logo{font-family:'Barlow Condensed',sans-serif;font-weight:800;font-size:26px;text-transform:uppercase;display:flex;align-items:center;gap:10px}
.logo span{width:32px;height:32px;background:#F2A900;display:inline-flex;align-items:center;justify-content:center}
main{max-width:1180px;margin:0 auto;padding:32px 24px 80px;display:grid;gap:28px}
h1,h2{font-family:'Barlow Condensed',sans-serif;font-weight:800;text-transform:uppercase;margin:0}
h1{font-size:44px;line-height:1}h2{font-size:28px;margin-bottom:14px}
.card{background:#FFFFFF;border:2px solid #1C1D1F;padding:22px}
.flash{background:#1C1D1F;color:#FFFFFF;padding:14px 18px;border-left:8px solid #F2A900}
.muted{color:#5A5D62}
table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px 8px;border-bottom:1px solid #E2E0DA;vertical-align:top}
th{font-size:13px;text-transform:uppercase;letter-spacing:.04em;color:#5A5D62}
.scroll{overflow-x:auto}
input,textarea{font:inherit;padding:9px 10px;border:2px solid #1C1D1F;background:#FFFFFF;min-height:44px}
input[type=time]{width:124px}input[type=number]{width:96px}
button{font:700 15px Barlow,sans-serif;min-height:44px;padding:0 18px;border:2px solid #1C1D1F;background:#F2A900;color:#1C1D1F;cursor:pointer}
button.ghost{background:#FFFFFF}
.row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.grid2{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,420px),1fr));gap:28px}
.day{display:grid;grid-template-columns:110px 1fr;gap:10px;align-items:center;padding:8px 0;border-bottom:1px solid #E2E0DA}
label.f{display:flex;flex-direction:column;gap:6px;font-weight:600}
@media (max-width:560px){.day{grid-template-columns:1fr}}
</style>
</head>
<body>
<div class="bar" aria-hidden="true"></div>
<header>
  <div class="logo"><span>P</span>Prymora demos</div>
  <?php if (is_admin()): ?>
  <form method="post" class="row"><span class="muted"><?= h($_SESSION['admin']) ?></span>
    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><button class="ghost" name="do" value="logout">Sign out</button></form>
  <?php endif; ?>
</header>
<main>
<?php if ($flash): ?><div class="flash" role="status"><?= h($flash) ?></div><?php endif; ?>

<?php if (!is_admin()): ?>
  <div class="card" style="max-width:520px">
    <h1>Sign in</h1>
    <p class="muted">Enter your admin email address. We'll send you a one-time sign-in link — no password needed.</p>
    <form method="post" class="row">
      <input type="hidden" name="do" value="request_link">
      <label for="em" class="f" style="flex:1 1 260px">Email<input id="em" type="email" name="email" required autocomplete="email"></label>
      <button type="submit" style="align-self:flex-end">Send sign-in link</button>
    </form>
  </div>
<?php else: ?>
  <section class="card">
    <h2>Upcoming demos</h2>
    <?php if (!$upcoming): ?><p class="muted">No demos booked yet.</p><?php else: ?>
    <div class="scroll"><table>
      <thead><tr><th>When (<?= h(tz_label()) ?>)</th><th>Who</th><th>Message</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($upcoming as $b): ?>
        <tr>
          <td><strong><?= h(fmt_local($b['start_utc'], 'D j M Y')) ?></strong><br><?= h(fmt_local($b['start_utc'], 'H:i')) ?>–<?= h(fmt_local($b['end_utc'], 'H:i')) ?></td>
          <td><strong><?= h($b['name']) ?></strong>, <?= h($b['company']) ?><br><a href="mailto:<?= h($b['email']) ?>?subject=<?= rawurlencode('Prymora demo — video call link') ?>"><?= h($b['email']) ?></a><?= $b['phone'] ? '<br>' . h($b['phone']) : '' ?></td>
          <td class="muted" style="max-width:340px"><?= nl2br(h($b['message'] ?? '')) ?></td>
          <td><form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= (int)$b['id'] ?>">
            <button class="ghost" name="do" value="cancel">Cancel</button></form></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
  </section>

  <div class="grid2">
    <section class="card">
      <h2>Weekly hours</h2>
      <p class="muted">Times you can take demos, in <?= h(tz_label()) ?>. Leave a day empty to close it. Up to two ranges per day (e.g. morning and afternoon).</p>
      <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="do" value="hours">
        <?php foreach ($days as $n => $label): $r = $hoursByDay[$n] ?? []; ?>
        <div class="day"><strong><?= $label ?></strong>
          <div class="row">
          <?php for ($i = 0; $i < 2; $i++): ?>
            <input type="time" step="900" name="s<?= $n ?>_<?= $i ?>" value="<?= h($r[$i]['start_hm'] ?? '') ?>" aria-label="<?= $label ?> range <?= $i + 1 ?> start">
            <span>–</span>
            <input type="time" step="900" name="e<?= $n ?>_<?= $i ?>" value="<?= h($r[$i]['end_hm'] ?? '') ?>" aria-label="<?= $label ?> range <?= $i + 1 ?> end">
          <?php endfor; ?>
          </div>
        </div>
        <?php endforeach; ?>
        <p><button type="submit">Save weekly hours</button></p>
      </form>
    </section>

    <div style="display:grid;gap:28px;align-content:start">
      <section class="card">
        <h2>Days off</h2>
        <form method="post" class="row">
          <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="do" value="block">
          <label class="f">From<input type="date" name="from" required></label>
          <label class="f">To<input type="date" name="to"></label>
          <label class="f" style="flex:1 1 160px">Note<input type="text" name="note" maxlength="120" placeholder="e.g. Site visit"></label>
          <button type="submit" style="align-self:flex-end">Block</button>
        </form>
        <?php if ($blocked): ?><table style="margin-top:14px"><tbody>
          <?php foreach ($blocked as $d): ?><tr><td><?= h((new DateTimeImmutable($d['day']))->format('D j M Y')) ?></td><td class="muted"><?= h($d['note'] ?? '') ?></td>
            <td><form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="day" value="<?= h($d['day']) ?>"><button class="ghost" name="do" value="unblock">Reopen</button></form></td></tr><?php endforeach; ?>
        </tbody></table><?php endif; ?>
      </section>

      <section class="card">
        <h2>Demo settings</h2>
        <form method="post" class="row">
          <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="do" value="settings">
          <label class="f">Length (min)<input type="number" name="duration_min" min="15" max="180" value="<?= setting('duration_min') ?>"></label>
          <label class="f">Gap after (min)<input type="number" name="buffer_min" min="0" max="120" value="<?= setting('buffer_min') ?>"></label>
          <label class="f">Notice (hours)<input type="number" name="notice_hours" min="0" max="336" value="<?= setting('notice_hours') ?>"></label>
          <label class="f">Book ahead (days)<input type="number" name="horizon_days" min="1" max="180" value="<?= setting('horizon_days') ?>"></label>
          <button type="submit" style="align-self:flex-end">Save</button>
        </form>
      </section>
    </div>
  </div>
<?php endif; ?>
</main>
</body>
</html>
