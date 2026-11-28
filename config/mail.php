<?php
// config/mail.php - SMTP & Email Notification Settings loaded from .env

require_once __DIR__ . '/bootstrap.php';

$appUrl      = rtrim((string) env('APP_URL', 'http://localhost'), '/');
$smtpHost    = (string) env('MAIL_HOST', '');
$smtpPort    = (int) env('MAIL_PORT', 587);
$smtpSecure  = (string) env('MAIL_ENCRYPTION', 'tls');
$smtpUser    = (string) env('MAIL_USERNAME', '');
$smtpPass    = (string) env('MAIL_PASSWORD', '');
$fromEmail   = (string) env('MAIL_FROM_ADDRESS', '');
$fromName    = (string) env('MAIL_FROM_NAME', 'ByteHRMS');
$portalUrl   = (string) env('MAIL_PORTAL_URL', $appUrl . '/public/dashboard.php');

return [
    // Keys expected by includes/schedule_mailer.php
    'smtp_host'    => $smtpHost,
    'smtp_port'    => $smtpPort,
    'smtp_secure'  => $smtpSecure,
    'smtp_user'    => $smtpUser,
    'smtp_pass'    => $smtpPass,
    'from_email'   => $fromEmail,
    'from_name'    => $fromName,
    'portal_url'   => $portalUrl,

    // Existing keys from your config/mail.php
    'app_url'      => $appUrl,
    'host'         => $smtpHost,
    'port'         => $smtpPort,
    'encryption'   => $smtpSecure,
    'username'     => $smtpUser,
    'password'     => $smtpPass,
    'from_address' => $fromEmail,
];
