<?php
declare(strict_types=1);

// Prymora demo booking — shared code. Not reachable from the web (.htaccess).

if (!defined('PRY_BOOKING')) { http_response_code(403); exit; }

function cfg(): array {
    static $c = null;
    if ($c === null) { $c = require __DIR__ . '/config.php'; }
    return $c;
}

function tz(): DateTimeZone { return new DateTimeZone(cfg()['timezone']); }
function utc(): DateTimeZone { return new DateTimeZone('UTC'); }

/** Folder for the SQLite database: outside public_html when possible. */
function data_dir(): string {
    $candidates = [dirname(__DIR__, 2) . '/prymora-booking-data', __DIR__ . '/data'];
    foreach ($candidates as $dir) {
        if (is_dir($dir) || @mkdir($dir, 0700, true)) {
            if (is_writable($dir)) {
                if ($dir === __DIR__ . '/data' && !file_exists("$dir/.htaccess")) {
                    file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
                }
                return $dir;
            }
        }
    }
    throw new RuntimeException('No writable data folder');
}

function db(): PDO {
    static $pdo = null;
    if ($pdo) return $pdo;
    $c = cfg();
    if ($c['db_dsn'] !== '') {
        $pdo = new PDO($c['db_dsn'], $c['db_user'], $c['db_pass']);
        $mysql = true;
    } else {
        $pdo = new PDO('sqlite:' . data_dir() . '/booking.sqlite');
        $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000;');
        $mysql = false;
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $id = $mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $txt = $mysql ? 'VARCHAR(255)' : 'TEXT';
    $long = $mysql ? 'TEXT' : 'TEXT';
    $pdo->exec("CREATE TABLE IF NOT EXISTS bookings (
        id $id, uid $txt NOT NULL, slot_key $txt NULL UNIQUE, start_utc $txt NOT NULL, end_utc $txt NOT NULL,
        name $txt NOT NULL, company $txt NOT NULL, email $txt NOT NULL, phone $txt NULL, message $long NULL,
        status $txt NOT NULL, cancel_token $txt NOT NULL, created_utc $txt NOT NULL, ip $txt NULL, visitor_tz $txt NULL)");
    try { $pdo->query('SELECT visitor_tz FROM bookings LIMIT 1'); }
    catch (PDOException) { $pdo->exec("ALTER TABLE bookings ADD COLUMN visitor_tz $txt NULL"); }
    $pdo->exec("CREATE TABLE IF NOT EXISTS hours (id $id, weekday INT NOT NULL, start_hm $txt NOT NULL, end_hm $txt NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS blocked (day $txt NOT NULL PRIMARY KEY, note $txt NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k $txt NOT NULL PRIMARY KEY, v $txt NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS hits (id $id, kind $txt NOT NULL, ip $txt NOT NULL, ts INT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS logins (token_hash $txt NOT NULL PRIMARY KEY, email $txt NOT NULL, expires INT NOT NULL)");
    // Retention, as promised on /privacy.html: IP addresses go 30 days after booking,
    // bookings go 12 months after the demo date, expired sign-in links straight away.
    $pdo->prepare('UPDATE bookings SET ip = NULL WHERE ip IS NOT NULL AND created_utc < ?')->execute([gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
    $pdo->prepare('DELETE FROM bookings WHERE start_utc < ?')->execute([gmdate('Y-m-d H:i:s', time() - 365 * 86400)]);
    $pdo->prepare('DELETE FROM logins WHERE expires < ?')->execute([time()]);
    return $pdo;
}

function setting(string $k): int {
    $row = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $row->execute([$k]);
    $v = $row->fetchColumn();
    return $v === false ? (int)cfg()['defaults'][$k] : (int)$v;
}

function set_setting(string $k, int $v): void {
    $pdo = db();
    $pdo->prepare('DELETE FROM settings WHERE k = ?')->execute([$k]);
    $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, (string)$v]);
}

function client_ip(): string { return substr($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', 0, 64); }

/** Simple rate limit: at most $max events of $kind per IP in $window seconds. */
function rate_ok(string $kind, int $max, int $window): bool {
    $pdo = db(); $now = time(); $ip = client_ip();
    $pdo->prepare('DELETE FROM hits WHERE ts < ?')->execute([$now - 86400]);
    $q = $pdo->prepare('SELECT COUNT(*) FROM hits WHERE kind = ? AND ip = ? AND ts > ?');
    $q->execute([$kind, $ip, $now - $window]);
    if ((int)$q->fetchColumn() >= $max) return false;
    $pdo->prepare('INSERT INTO hits (kind, ip, ts) VALUES (?, ?, ?)')->execute([$kind, $ip, $now]);
    return true;
}

function weekly_hours(): array {
    return db()->query('SELECT weekday, start_hm, end_hm FROM hours ORDER BY weekday, start_hm')->fetchAll();
}

function blocked_days(): array {
    return db()->query('SELECT day, note FROM blocked ORDER BY day')->fetchAll();
}

/** Active bookings that overlap [from, to) in UTC, as [start, end] DateTime pairs. */
function busy_between(DateTimeImmutable $from, DateTimeImmutable $to): array {
    $q = db()->prepare("SELECT start_utc, end_utc FROM bookings WHERE status = 'confirmed' AND end_utc > ? AND start_utc < ?");
    $q->execute([$from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')]);
    $out = [];
    foreach ($q->fetchAll() as $r) {
        $out[] = [new DateTimeImmutable($r['start_utc'], utc()), new DateTimeImmutable($r['end_utc'], utc())];
    }
    return $out;
}

/** Bookable slot starts (UTC) grouped by local date. */
function available_slots(?DateTimeImmutable $now = null): array {
    $now = $now ?? new DateTimeImmutable('now', utc());
    $dur = setting('duration_min'); $buf = setting('buffer_min');
    $earliest = $now->modify('+' . setting('notice_hours') . ' hours');
    $horizonEnd = $now->modify('+' . setting('horizon_days') . ' days');
    $hours = weekly_hours();
    if (!$hours) return [];
    $blocked = array_column(blocked_days(), 'day');
    $busy = busy_between($now, $horizonEnd->modify('+1 day'));
    $days = [];
    $day = $now->setTimezone(tz())->setTime(0, 0);
    $lastDay = $horizonEnd->setTimezone(tz())->setTime(0, 0);
    while ($day <= $lastDay) {
        $ymd = $day->format('Y-m-d');
        $wd = (int)$day->format('N');
        if (!in_array($ymd, $blocked, true)) {
            foreach ($hours as $h) {
                if ((int)$h['weekday'] !== $wd) continue;
                [$sh, $sm] = array_map('intval', explode(':', $h['start_hm']));
                [$eh, $em] = array_map('intval', explode(':', $h['end_hm']));
                $t = $day->setTime($sh, $sm);
                $rangeEnd = $day->setTime($eh, $em);
                while ($t->modify("+$dur minutes") <= $rangeEnd) {
                    $s = $t->setTimezone(utc());
                    $e = $s->modify("+$dur minutes");
                    if ($s >= $earliest && $s <= $horizonEnd) {
                        $free = true;
                        foreach ($busy as [$bs, $be]) {
                            if ($s < $be->modify("+$buf minutes") && $e->modify("+$buf minutes") > $bs) { $free = false; break; }
                        }
                        if ($free) $days[$ymd][] = $s->format('Y-m-d\TH:i:s\Z');
                    }
                    $t = $t->modify('+' . ($dur + $buf) . ' minutes');
                }
            }
        }
        $day = $day->modify('+1 day');
    }
    foreach ($days as &$list) { sort($list); $list = array_values(array_unique($list)); }
    return $days;
}

function token(): string { return bin2hex(random_bytes(24)); }

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function fmt_local(string $utcStr, string $fmt = 'l j F Y, H:i', ?string $zone = null): string {
    return (new DateTimeImmutable($utcStr, utc()))->setTimezone(valid_tz($zone) ? new DateTimeZone($zone) : tz())->format($fmt);
}

function valid_tz(?string $zone): bool {
    return $zone !== null && $zone !== '' && in_array($zone, DateTimeZone::listIdentifiers(), true);
}

/** "Europe/Istanbul" -> "Istanbul time"; falls back to Haluk's zone. */
function tz_label(?string $zone = null): string {
    $z = valid_tz($zone) ? $zone : cfg()['timezone'];
    if ($z === 'UTC') return 'UTC';
    $parts = explode('/', $z);
    return str_replace('_', ' ', end($parts)) . ' time';
}

function ics(array $b, string $method): string {
    $c = cfg();
    $dt = fn(string $s) => (new DateTimeImmutable($s, utc()))->format('Ymd\THis\Z');
    $esc = fn(string $s) => str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n"], $s);
    $status = $method === 'CANCEL' ? 'CANCELLED' : 'CONFIRMED';
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Prymora//Demo booking//EN', "METHOD:$method",
        'BEGIN:VEVENT',
        'UID:' . $b['uid'],
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $dt($b['start_utc']),
        'DTEND:' . $dt($b['end_utc']),
        'SUMMARY:' . $esc('Prymora demo — ' . $b['name'] . ' (' . $b['company'] . ')'),
        'DESCRIPTION:' . $esc("Prymora demo with Haluk Enginar.\nThe video call link will be sent by email.\n\nCancel: " . $c['site_url'] . '/booking/cancel.php?t=' . $b['cancel_token']),
        'ORGANIZER;CN=Haluk Enginar:mailto:' . $c['admin_emails'][0],
        'ATTENDEE;CN=' . $esc($b['name']) . ';RSVP=FALSE:mailto:' . $b['email'],
        "STATUS:$status",
        'SEQUENCE:' . ($method === 'CANCEL' ? '1' : '0'),
        'END:VEVENT', 'END:VCALENDAR',
    ];
    // RFC 5545: fold lines longer than 75 octets, never splitting a UTF-8 character.
    $fold = function (string $line): string {
        $out = ''; $cur = '';
        foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) as $ch) {
            if (strlen($cur) + strlen($ch) > ($out === '' ? 75 : 74)) { $out .= ($out === '' ? '' : "\r\n ") . $cur; $cur = ''; }
            $cur .= $ch;
        }
        return $out === '' ? $cur : $out . "\r\n " . $cur;
    };
    return implode("\r\n", array_map($fold, $lines)) . "\r\n";
}

function send_mail(string $to, string $subject, string $text, ?string $icsBody = null, string $icsMethod = 'REQUEST', ?string $replyTo = null): bool {
    $c = cfg();
    $from = $c['mail_from'];
    $boundary = 'pry_' . bin2hex(random_bytes(8));
    $encSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $headers = [
        'From: ' . '=?UTF-8?B?' . base64_encode($c['mail_from_name']) . "?= <$from>",
        'MIME-Version: 1.0',
    ];
    if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) $headers[] = "Reply-To: $replyTo";
    if ($icsBody === null) {
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: 8bit';
        $body = $text;
    } else {
        $headers[] = "Content-Type: multipart/mixed; boundary=\"$boundary\"";
        $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n$text\r\n"
              . "--$boundary\r\nContent-Type: text/calendar; charset=UTF-8; method=$icsMethod\r\nContent-Transfer-Encoding: base64\r\n"
              . "Content-Disposition: attachment; filename=\"prymora-demo.ics\"\r\n\r\n"
              . chunk_split(base64_encode($icsBody)) . "--$boundary--\r\n";
    }
    if (getenv('PRY_TEST_MAILDIR') && !getenv('PRY_TEST_SMTP')) { // local tests write mail to files
        file_put_contents(getenv('PRY_TEST_MAILDIR') . '/' . microtime(true) . '.eml', "To: $to\r\nSubject: $subject\r\n" . implode("\r\n", $headers) . "\r\n\r\n$body");
        return true;
    }
    $secret = data_dir() . '/smtp.secret';
    $err = '';
    if (is_readable($secret) && ($pass = trim((string)file_get_contents($secret))) !== '') {
        $via = 'smtp';
        $ok = smtp_send($to, $encSubject, $body, $headers, $pass, $err);
    } else {
        $via = 'php-mail';
        $ok = mail($to, $encSubject, $body, implode("\r\n", $headers), '-f' . $from);
        if (!$ok) $err = (string)(error_get_last()['message'] ?? '');
    }
    @file_put_contents(data_dir() . '/mail.log', gmdate('Y-m-d H:i:s') . ' ' . ($ok ? 'sent' : 'FAILED') . " via=$via to=*@" . substr((string)strrchr($to, '@'), 1) . " subject=\"$subject\"" . ($err !== '' ? " error=\"$err\"" : '') . "\n", FILE_APPEND);
    return $ok;
}

/**
 * Send through the mailbox's own SMTP login (smtp.hostinger.com, SSL on 465).
 * The password lives in prymora-booking-data/smtp.secret, outside the website folder.
 */
function smtp_send(string $to, string $encSubject, string $body, array $headers, string $pass, string &$err): bool {
    $c = cfg();
    $host = $c['smtp_host'] ?? 'smtp.hostinger.com';
    $port = (int)($c['smtp_port'] ?? 465);
    $user = $c['smtp_user'] ?? $c['mail_from'];
    $from = $c['mail_from'];
    $s = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . "$host:$port", $no, $msg, 15);
    if (!$s) { $err = "connect: $msg"; return false; }
    stream_set_timeout($s, 15);
    $read = function () use ($s): string {
        $all = '';
        while (($line = fgets($s, 1024)) !== false) { $all .= $line; if (strlen($line) < 4 || $line[3] === ' ') break; }
        return $all;
    };
    // $label names the step in the log; the line itself is never logged (it may hold the password).
    $cmd = function (?string $line, string $want, string $label) use ($s, $read, &$err): bool {
        if ($line !== null) fwrite($s, $line . "\r\n");
        $r = $read();
        if (strncmp($r, $want, strlen($want)) !== 0) { $err = $label . ': ' . trim(str_replace('"', "'", $r)); return false; }
        return true;
    };
    $helo = parse_url($c['site_url'], PHP_URL_HOST) ?: 'localhost';
    $msgId = '<' . bin2hex(random_bytes(12)) . '@' . $helo . '>';
    $head = array_merge(["Date: " . date('r'), "To: <$to>", "Subject: $encSubject", "Message-ID: $msgId"], $headers);
    $data = implode("\r\n", $head) . "\r\n\r\n" . preg_replace("/\r?\n/", "\r\n", $body);
    $data = preg_replace('/^\./m', '..', $data); // dot-stuffing
    $ok = $cmd(null, '220', 'greeting') && $cmd("EHLO $helo", '250', 'ehlo') && $cmd('AUTH LOGIN', '334', 'auth')
       && $cmd(base64_encode($user), '334', 'user') && $cmd(base64_encode($pass), '235', 'password')
       && $cmd("MAIL FROM:<$from>", '250', 'from') && $cmd("RCPT TO:<$to>", '25', 'to') && $cmd('DATA', '354', 'data')
       && $cmd($data . "\r\n.", '250', 'message');
    if (!$ok && $err === '') $err = 'no reply';
    @fwrite($s, "QUIT\r\n"); fclose($s);
    return $ok;
}

function booking_by_token(string $t): ?array {
    if (!preg_match('/^[a-f0-9]{48}$/', $t)) return null;
    $q = db()->prepare('SELECT * FROM bookings WHERE cancel_token = ?');
    $q->execute([$t]);
    return $q->fetch() ?: null;
}

function cancel_booking(array $b, string $by): void {
    db()->prepare("UPDATE bookings SET status = 'cancelled', slot_key = NULL WHERE id = ?")->execute([$b['id']]);
    $c = cfg();
    $when = fmt_local($b['start_utc']);
    $vtz = $b['visitor_tz'] ?? null;
    $vwhen = fmt_local($b['start_utc'], 'l j F Y, H:i', $vtz) . ' (' . tz_label($vtz) . ')';
    $ics = ics($b, 'CANCEL');
    $who = $by === 'admin' ? 'Haluk Enginar' : $b['name'];
    send_mail($b['email'], 'Cancelled: Prymora demo, ' . fmt_local($b['start_utc'], 'l j F Y, H:i', $vtz),
        "Hello {$b['name']},\n\nYour Prymora demo on $vwhen has been cancelled by $who.\n\nTo book another time: {$c['site_url']}/#demo\n\nPrymora", $ics, 'CANCEL', $c['admin_emails'][0]);
    foreach ($c['admin_emails'] as $a) {
        send_mail($a, 'Cancelled: Prymora demo — ' . $b['company'] . ', ' . $when,
            "The demo with {$b['name']} ({$b['company']}, {$b['email']}) on $when (" . tz_label() . ") was cancelled by $who.", $ics, 'CANCEL');
    }
}
