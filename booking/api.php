<?php
declare(strict_types=1);
define('PRY_BOOKING', 1);
require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        out([
            'ok' => true,
            'timezone' => cfg()['timezone'],
            'duration_min' => setting('duration_min'),
            'days' => available_slots(),
        ]);
    }

    if ($method !== 'POST') out(['ok' => false, 'error' => 'method'], 405);

    $in = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($in)) out(['ok' => false, 'error' => 'Invalid request.'], 400);

    // Honeypot: real visitors never fill this hidden field.
    if (!empty($in['website'])) out(['ok' => true, 'start' => $in['start'] ?? null]);

    $clean = fn($k, $max) => trim(mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)($in[$k] ?? '')), 0, $max));
    $name = $clean('name', 120); $company = $clean('company', 160);
    $email = $clean('email', 190); $phone = $clean('phone', 40); $message = $clean('message', 2000);
    $start = $clean('start', 30);
    $vtz = $clean('tz', 64); if (!valid_tz($vtz)) $vtz = null;

    if ($name === '' || $company === '') out(['ok' => false, 'error' => 'Please enter your name and company.'], 422);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(['ok' => false, 'error' => 'Please enter a valid email address.'], 422);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $start)) out(['ok' => false, 'error' => 'Please choose a time.'], 422);
    if (!rate_ok('book', 5, 3600)) out(['ok' => false, 'error' => 'Too many requests. Please try again later or email us.'], 429);

    $pdo = db();
    $sqlite = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
    $sqlite ? $pdo->exec('BEGIN IMMEDIATE') : $pdo->beginTransaction();
    $rollback = function () use ($pdo, $sqlite) { try { $sqlite ? $pdo->exec('ROLLBACK') : $pdo->rollBack(); } catch (Throwable) {} };
    try {
        $all = array_merge(...array_values(available_slots() ?: [[]]));
        if (!in_array($start, $all, true)) {
            $rollback();
            out(['ok' => false, 'error' => 'Sorry, that time was just taken. Please choose another.', 'refresh' => true], 409);
        }
        $s = new DateTimeImmutable($start, utc());
        $e = $s->modify('+' . setting('duration_min') . ' minutes');
        $b = [
            'uid' => token() . '@prymora.tech',
            'slot_key' => $s->format('Y-m-d H:i:s'),
            'start_utc' => $s->format('Y-m-d H:i:s'),
            'end_utc' => $e->format('Y-m-d H:i:s'),
            'name' => $name, 'company' => $company, 'email' => $email,
            'phone' => $phone ?: null, 'message' => $message ?: null,
            'status' => 'confirmed', 'cancel_token' => token(),
            'created_utc' => gmdate('Y-m-d H:i:s'), 'ip' => client_ip(), 'visitor_tz' => $vtz,
        ];
        $cols = implode(',', array_keys($b));
        $marks = implode(',', array_fill(0, count($b), '?'));
        $pdo->prepare("INSERT INTO bookings ($cols) VALUES ($marks)")->execute(array_values($b));
        $sqlite ? $pdo->exec('COMMIT') : $pdo->commit();
    } catch (PDOException $ex) {
        $rollback();
        out(['ok' => false, 'error' => 'Sorry, that time was just taken. Please choose another.', 'refresh' => true], 409);
    }

    $c = cfg();
    $when = fmt_local($b['start_utc']);                       // Haluk's time
    $vwhen = fmt_local($b['start_utc'], 'l j F Y, H:i', $vtz); // visitor's time
    $cancel = $c['site_url'] . '/booking/cancel.php?t=' . $b['cancel_token'];
    $ics = ics($b, 'REQUEST');
    send_mail($email, 'Confirmed: Prymora demo, ' . $vwhen,
        "Hello $name,\n\nThank you for booking a Prymora demo.\n\nWhen: $vwhen (" . tz_label($vtz) . "), " . setting('duration_min') . " minutes\nWith: Haluk Enginar, founder of Prymora\n\n"
        . "Haluk will email you the video call link before the demo. If you would like us to load one of your own contracts, reply to this email.\n\n"
        . "Need to cancel? $cancel\n\nPrymora — " . $c['site_url'], $ics, 'REQUEST', $c['admin_emails'][0]);
    foreach ($c['admin_emails'] as $a) {
        send_mail($a, 'New demo: ' . $company . ' — ' . $when,
            "New Prymora demo booking.\n\nWhen: $when (" . tz_label() . ")"
            . ($vtz && $vtz !== $c['timezone'] ? "\nTheir time: $vwhen (" . tz_label($vtz) . ")" : '')
            . "\nName: $name\nCompany: $company\nEmail: $email\n"
            . ($phone ? "Phone: $phone\n" : '') . ($message ? "\nMessage:\n$message\n" : '')
            . "\nPlease send the video call link to $email.\n\nManage bookings: {$c['site_url']}/admin/", $ics, 'REQUEST', $email);
    }

    out(['ok' => true, 'start' => $start]);
} catch (Throwable $t) {
    error_log('[prymora-booking] ' . $t->getMessage());
    out(['ok' => false, 'error' => 'Booking is temporarily unavailable. Please email haluk.enginar@prymora.tech.'], 500);
}
