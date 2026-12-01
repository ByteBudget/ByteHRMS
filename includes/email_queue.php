<?php
// includes/email_queue.php - Database-Backed Email Queue & Worker

require_once __DIR__ . '/schedule_mailer.php';

if (!function_exists('enqueueEmail')) {
    /**
     * Adds an email to the database queue to be sent by the cron worker.
     */
    function enqueueEmail(
        PDO $pdo,
        string $toEmail,
        string $subject,
        string $bodyText,
        ?string $recipientName = null,
        ?string $scheduledAt = null
    ): int|false {
        $toEmail = trim($toEmail);
        $subject = trim($subject);

        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL) || $subject === '') {
            error_log('enqueueEmail skipped: invalid recipient or subject.');
            return false;
        }

        $sched = ($scheduledAt !== null && trim($scheduledAt) !== '')
            ? date('Y-m-d H:i:s', strtotime($scheduledAt))
            : date('Y-m-d H:i:s');

        try {
            $stmt = $pdo->prepare('
                INSERT INTO email_queue (
                    recipient_email, recipient_name, subject, body_text, status, scheduled_at
                ) VALUES (
                    :email, :name, :subject, :body, "pending", :sched
                )
            ');
            $stmt->execute([
                'email'   => substr($toEmail, 0, 150),
                'name'    => $recipientName !== null && trim($recipientName) !== '' ? substr(trim($recipientName), 0, 150) : null,
                'subject' => substr($subject, 0, 255),
                'body'    => $bodyText,
                'sched'   => $sched,
            ]);

            return (int)$pdo->lastInsertId();
        } catch (\Throwable $e) {
            error_log('enqueueEmail error: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('processEmailQueue')) {
    /**
     * Processes pending/retryable emails in batches. Safe to run from CLI cron.
     *
     * @return array{claimed: int, sent: int, failed: int, errors: array<int, string>}
     */
    function processEmailQueue(PDO $pdo, int $batchSize = 25): array {
        $batchSize = max(1, min(200, $batchSize));
        $stats = [
            'claimed' => 0,
            'sent'    => 0,
            'failed'  => 0,
            'errors'  => [],
        ];

        $ids = [];
        try {
            $pdo->beginTransaction();

            $selectStmt = $pdo->prepare('
                SELECT queue_id
                FROM email_queue
                WHERE scheduled_at <= NOW()
                  AND (
                      status = "pending"
                      OR (status = "failed" AND attempts < max_attempts)
                  )
                ORDER BY scheduled_at ASC, queue_id ASC
                LIMIT ' . (int)$batchSize . '
                FOR UPDATE
            ');
            $selectStmt->execute();
            $ids = $selectStmt->fetchAll(PDO::FETCH_COLUMN);

            if (!empty($ids)) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $claimStmt = $pdo->prepare(
                    "UPDATE email_queue
                     SET status = 'processing', attempts = attempts + 1
                     WHERE queue_id IN ({$placeholders})"
                );
                $claimStmt->execute(array_map('intval', $ids));
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('processEmailQueue claim error: ' . $e->getMessage());
            $stats['errors'][] = 'Queue claim failed: ' . $e->getMessage();
            return $stats;
        }

        if (empty($ids)) {
            return $stats;
        }

        $stats['claimed'] = count($ids);

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $fetchStmt = $pdo->prepare(
            "SELECT queue_id, recipient_email, subject, body_text
             FROM email_queue
             WHERE queue_id IN ({$placeholders})
             ORDER BY queue_id ASC"
        );
        $fetchStmt->execute(array_map('intval', $ids));
        $jobs = $fetchStmt->fetchAll(PDO::FETCH_ASSOC);

        $markSentStmt = $pdo->prepare(
            'UPDATE email_queue
             SET status = "sent", sent_at = NOW(), last_error = NULL
             WHERE queue_id = :id'
        );
        $markFailedStmt = $pdo->prepare(
            'UPDATE email_queue
             SET status = "failed", last_error = :err
             WHERE queue_id = :id'
        );

        foreach ($jobs as $job) {
            $qid     = (int)$job['queue_id'];
            $toEmail = (string)$job['recipient_email'];
            $subject = (string)$job['subject'];
            $body    = (string)$job['body_text'];

            $ok = sendSystemEmail($toEmail, $subject, $body);
            if ($ok) {
                $markSentStmt->execute(['id' => $qid]);
                $stats['sent']++;
            } else {
                $errMsg = 'sendSystemEmail returned false';
                $markFailedStmt->execute([
                    'id'  => $qid,
                    'err' => substr($errMsg, 0, 500),
                ]);
                $stats['failed']++;
                $stats['errors'][] = "Queue #{$qid} ({$toEmail}): {$errMsg}";
            }
        }

        if (function_exists('logAudit') && ($stats['sent'] > 0 || $stats['failed'] > 0)) {
            logAudit(
                $pdo,
                'email_queue.processed',
                'email_queue',
                null,
                'Processed email queue: ' . $stats['sent'] . ' sent, ' . $stats['failed'] . ' failed',
                null,
                [
                    'claimed' => $stats['claimed'],
                    'sent'    => $stats['sent'],
                    'failed'  => $stats['failed'],
                ]
            );
        }

        return $stats;
    }
}
