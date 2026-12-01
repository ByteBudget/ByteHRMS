<?php
// cron/process_email_queue.php - Cron Worker for Audit Alerts & Outgoing Email Queue

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit_alert_worker.php';
require_once __DIR__ . '/../includes/email_queue.php';

$alertStats = processAuditAlertNotifications($pdo);
$queueStats = processEmailQueue($pdo, 25);

echo sprintf(
    "[%s] alerts(scanned=%d matched=%d enqueued=%d last_id=%d) queue(claimed=%d sent=%d failed=%d)\n",
    date('Y-m-d H:i:s'),
    $alertStats['scanned'],
    $alertStats['matched'],
    $alertStats['enqueued'],
    $alertStats['last_audit_id'],
    $queueStats['claimed'],
    $queueStats['sent'],
    $queueStats['failed']
);

if (!empty($queueStats['errors'])) {
    foreach ($queueStats['errors'] as $err) {
        fwrite(STDERR, "ERROR: {$err}\n");
    }
    exit(1);
}

exit(0);

