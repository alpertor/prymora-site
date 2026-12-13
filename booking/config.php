<?php
// Prymora demo booking — settings.
// Weekly hours, blocked days and demo length are edited by Haluk on /admin, not here.

return [
    // Who may sign in to /admin (login link is emailed to this address).
    'admin_emails' => ['haluk.enginar@prymora.tech'],

    // Sender of all booking emails: the info@ mailbox. Replies from visitors go to Haluk.
    'mail_from'      => 'haluk.enginar@prymora.tech',
    'mail_from_name' => 'Prymora',

    // Outgoing mail goes through the mailbox's SMTP login. The password is NOT kept here:
    // put it alone in a file named smtp.secret inside the prymora-booking-data folder
    // (next to public_html, not inside it). Without that file the site falls back to PHP mail().
    'smtp_host' => 'smtp.hostinger.com',
    'smtp_port' => 465,
    'smtp_user' => 'haluk.enginar@prymora.tech',

    'site_url'  => 'https://prymora.tech',
    'timezone'  => 'Europe/Istanbul',   // Haluk's time: weekly hours, admin page, his emails

    // Defaults until changed on /admin.
    'defaults' => [
        'duration_min'  => 45,   // demo length
        'buffer_min'    => 15,   // gap between demos
        'notice_hours'  => 24,   // earliest booking from now
        'horizon_days'  => 28,   // how far ahead visitors can book
    ],

    // Database: leave empty to use SQLite (stored outside the website folder).
    // For MySQL, fill e.g. 'mysql:host=localhost;dbname=u123_booking;charset=utf8mb4'.
    'db_dsn'  => '',
    'db_user' => '',
    'db_pass' => '',
];
