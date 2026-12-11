<?php
// includes/citations.php - Disciplinary Citations & Write-Up Helpers

declare(strict_types=1);

require_once __DIR__ . '/../config/citation_settings.php';

/**
 * Supported disciplinary citation types matching the `citations` table enum.
 */
function getCitationTypes(): array
{
    return [
        'verbal_warning'  => 'Verbal Warning',
        'written_warning' => 'Written Warning',
        'final_warning'   => 'Final Warning',
        'suspension'      => 'Suspension',
    ];
}

/**
 * Determine whether the current user session can manage (create/delete) citations.
 */
function canManageCitations(array $session): bool
{
    $roles = $session['roles'] ?? [];
    if (!is_array($roles)) {
        $roles = [];
    }

    return in_array('admin', $roles, true)
        || in_array('manager', $roles, true)
        || in_array('hr_specialist', $roles, true);
}

/**
 * Determine whether the current user session can view disciplinary records.
 */
function canViewCitations(array $session): bool
{
    if (canManageCitations($session)) {
        return true;
    }

    $settings = getCitationSettings();
    if (empty($settings['employee_can_view_own'])) {
        return false;
    }

    return !empty($session['employee_id']) || !empty($session['user_id']);
}

/**
 * Resolve the issuing employee_id for the current user session.
 */
function resolveIssuerEmployeeId(PDO $pdo, array $session): ?int
{
    $sessionEmpId = (int)($session['employee_id'] ?? 0);
    if ($sessionEmpId > 0) {
        $chk = $pdo->prepare('SELECT employee_id FROM employees WHERE employee_id = :eid LIMIT 1');
        $chk->execute(['eid' => $sessionEmpId]);
        if ($chk->fetchColumn()) {
            return $sessionEmpId;
        }
    }

    $userId = (int)($session['user_id'] ?? 0);
    if ($userId > 0) {
        $byUser = $pdo->prepare('SELECT employee_id FROM employees WHERE user_id = :uid LIMIT 1');
        $byUser->execute(['uid' => $userId]);
        $found = $byUser->fetchColumn();
        if ($found !== false && $found !== null) {
            return (int)$found;
        }
    }

    return null;
}

/**
 * Evaluate whether an employee's warning count meets or exceeds the configured flag threshold.
 *
 * @return array{
 *     flagged: bool,
 *     warning_count: int,
 *     threshold: int,
 *     lookback_days: int,
 *     summary: string
 * }
 */
function evaluateEmployeeWarningFlag(PDO $pdo, int $employeeId): array
{
    $settings  = getCitationSettings();
    $threshold = max(1, (int)$settings['warning_threshold']);
    $days      = max(0, (int)$settings['lookback_days']);
    $types     = $settings['counted_types'];

    if ($employeeId <= 0 || empty($types)) {
        return [
            'flagged'       => false,
            'warning_count' => 0,
            'threshold'     => $threshold,
            'lookback_days' => $days,
            'summary'       => "0/{$threshold} warnings",
        ];
    }

    $placeholders = implode(', ', array_fill(0, count($types), '?'));
    $sql = "SELECT COUNT(*) FROM citations WHERE employee_id = ? AND citation_type IN ({$placeholders})";
    $params = array_merge([$employeeId], $types);

    if ($days > 0) {
        $sql .= ' AND incident_date >= DATE_SUB(CURRENT_DATE(), INTERVAL ? DAY)';
        $params[] = $days;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $count = (int)$stmt->fetchColumn();

    $windowText = $days > 0 ? "last {$days}d" : 'all-time';

    return [
        'flagged'       => $count >= $threshold,
        'warning_count' => $count,
        'threshold'     => $threshold,
        'lookback_days' => $days,
        'summary'       => "{$count}/{$threshold} ({$windowText})",
    ];
}

/**
 * Create a disciplinary citation and record an audit log entry.
 *
 * @param PDO   $pdo
 * @param array $data Keys: employee_id, issued_by, citation_type, incident_date, description, action_plan
 * @return int New citation_id
 */
function createCitation(PDO $pdo, array $data): int
{
    $employeeId   = (int)($data['employee_id'] ?? 0);
    $issuedBy     = (int)($data['issued_by'] ?? 0);
    $citationType = trim((string)($data['citation_type'] ?? ''));
    $incidentDate = trim((string)($data['incident_date'] ?? ''));
    $description  = trim((string)($data['description'] ?? ''));
    $actionPlan   = trim((string)($data['action_plan'] ?? ''));

    $validTypes = getCitationTypes();
    if ($employeeId <= 0) {
        throw new InvalidArgumentException('Please select an employee for this write-up.');
    }
    if ($issuedBy <= 0) {
        throw new InvalidArgumentException('Unable to determine the issuing manager or HR employee record.');
    }
    if (!array_key_exists($citationType, $validTypes)) {
        throw new InvalidArgumentException('Please select a valid disciplinary action type.');
    }

    $dateObj = DateTimeImmutable::createFromFormat('Y-m-d', $incidentDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $incidentDate) {
        throw new InvalidArgumentException('Please enter a valid incident date.');
    }

    if ($description === '') {
        throw new InvalidArgumentException('Please provide a description of the incident or policy violation.');
    }

    $settings = getCitationSettings();
    $priorFlag = evaluateEmployeeWarningFlag($pdo, $employeeId);
    if (!empty($settings['require_action_plan_on_flag']) && !empty($priorFlag['flagged']) && $actionPlan === '') {
        throw new InvalidArgumentException(
            'This employee already has an active warning flag (' . $priorFlag['summary'] . '). A Corrective Action Plan is required.'
        );
    }

    $empStmt = $pdo->prepare('SELECT employee_id, first_name, last_name FROM employees WHERE employee_id = :eid LIMIT 1');
    $empStmt->execute(['eid' => $employeeId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
    if (!$emp) {
        throw new RuntimeException('Target employee not found.');
    }

    $stmt = $pdo->prepare('
        INSERT INTO citations (
            employee_id, issued_by, citation_type, incident_date, description, action_plan
        ) VALUES (
            :employee_id, :issued_by, :citation_type, :incident_date, :description, :action_plan
        )
    ');
    $stmt->execute([
        'employee_id'   => $employeeId,
        'issued_by'     => $issuedBy,
        'citation_type' => $citationType,
        'incident_date' => $incidentDate,
        'description'   => $description,
        'action_plan'   => $actionPlan !== '' ? $actionPlan : null,
    ]);

    $citationId = (int)$pdo->lastInsertId();

    if (function_exists('logAudit')) {
        $empFullName = trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']);
        logAudit(
            $pdo,
            'citation.created',
            'citations',
            $citationId,
            sprintf(
                'Issued %s (%s) to %s (#%d) for incident on %s',
                $validTypes[$citationType],
                $citationType,
                $empFullName,
                $employeeId,
                $incidentDate
            )
        );
    }

    $postFlag = evaluateEmployeeWarningFlag($pdo, $employeeId);
    if (!empty($settings['notify_hr_on_flag']) && empty($priorFlag['flagged']) && !empty($postFlag['flagged']) && function_exists('logAudit')) {
        logAudit(
            $pdo,
            'citation.threshold_reached',
            'employee',
            $employeeId,
            'Employee #' . $employeeId . ' reached warning flag threshold (' . $postFlag['summary'] . ') after citation #' . $citationId,
            ['flagged' => false, 'warning_count' => $priorFlag['warning_count'] ?? 0, 'threshold' => $postFlag['threshold']],
            ['flagged' => true, 'warning_count' => $postFlag['warning_count'], 'threshold' => $postFlag['threshold'], 'citation_id' => $citationId]
        );
    }

    return $citationId;
}

/**
 * Delete a citation by ID and record an audit log entry.
 */
function deleteCitation(PDO $pdo, int $citationId): bool
{
    if ($citationId <= 0) {
        return false;
    }

    $fetch = $pdo->prepare('
        SELECT c.*, e.first_name, e.last_name
        FROM citations c
        JOIN employees e ON c.employee_id = e.employee_id
        WHERE c.citation_id = :id
        LIMIT 1
    ');
    $fetch->execute(['id' => $citationId]);
    $row = $fetch->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }

    $del = $pdo->prepare('DELETE FROM citations WHERE citation_id = :id');
    $del->execute(['id' => $citationId]);

    if ($del->rowCount() > 0 && function_exists('logAudit')) {
        $empName = trim((string)$row['first_name'] . ' ' . (string)$row['last_name']);
        logAudit(
            $pdo,
            'citation.deleted',
            'citations',
            $citationId,
            sprintf(
                'Deleted citation #%d (%s) for %s (#%d) dated %s',
                $citationId,
                (string)$row['citation_type'],
                $empName,
                (int)$row['employee_id'],
                (string)$row['incident_date']
            )
        );
    }

    return $del->rowCount() > 0;
}

/**
 * Fetch filtered citations according to viewer role/session.
 *
 * @param PDO   $pdo
 * @param array $filters Keys: employee_id, citation_type, date_from, date_to
 * @param array $session Current user session
 * @return array
 */
function getFilteredCitations(PDO $pdo, array $filters, array $session): array
{
    $where  = [];
    $params = [];

    if (!canManageCitations($session)) {
        $viewerEmpId = (int)($session['employee_id'] ?? 0);
        if ($viewerEmpId <= 0) {
            return [];
        }
        $where[] = 'c.employee_id = :viewer_emp_id';
        $params['viewer_emp_id'] = $viewerEmpId;
    } elseif (!empty($filters['employee_id']) && (int)$filters['employee_id'] > 0) {
        $where[] = 'c.employee_id = :employee_id';
        $params['employee_id'] = (int)$filters['employee_id'];
    }

    $validTypes = getCitationTypes();
    $typeFilter = trim((string)($filters['citation_type'] ?? ''));
    if ($typeFilter !== '' && array_key_exists($typeFilter, $validTypes)) {
        $where[] = 'c.citation_type = :citation_type';
        $params['citation_type'] = $typeFilter;
    }

    $dateFrom = trim((string)($filters['date_from'] ?? ''));
    if ($dateFrom !== '') {
        $df = DateTimeImmutable::createFromFormat('Y-m-d', $dateFrom);
        if ($df && $df->format('Y-m-d') === $dateFrom) {
            $where[] = 'c.incident_date >= :date_from';
            $params['date_from'] = $dateFrom;
        }
    }

    $dateTo = trim((string)($filters['date_to'] ?? ''));
    if ($dateTo !== '') {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $dateTo);
        if ($dt && $dt->format('Y-m-d') === $dateTo) {
            $where[] = 'c.incident_date <= :date_to';
            $params['date_to'] = $dateTo;
        }
    }

    $sql = '
        SELECT
            c.citation_id,
            c.employee_id,
            c.issued_by,
            c.citation_type,
            c.incident_date,
            c.description,
            c.action_plan,
            c.created_at,
            emp.first_name AS emp_first_name,
            emp.last_name  AS emp_last_name,
            emp.work_email AS emp_email,
            dept.department_name,
            iss.first_name AS issuer_first_name,
            iss.last_name  AS issuer_last_name
        FROM citations c
        JOIN employees emp ON c.employee_id = emp.employee_id
        LEFT JOIN departments dept ON emp.department_id = dept.department_id
        JOIN employees iss ON c.issued_by = iss.employee_id
    ';

    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY c.incident_date DESC, c.citation_id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
