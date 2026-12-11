<?php
// includes/holidays.php - Company Holiday Lookup & Schedule Conflict Helpers

declare(strict_types=1);

/**
 * Check if a given date (or date range) falls on a company holiday.
 * Matches company-wide holidays (location_id IS NULL) and optionally a specific location_id.
 */
function findCompanyHolidayConflict(
    PDO $pdo,
    string $startDate,
    ?string $endDate = null,
    ?int $locationId = null
): ?array {
    $endDate = $endDate ?: $startDate;

    $sql = '
        SELECT h.*, l.location_name
        FROM company_holidays h
        LEFT JOIN locations l ON h.location_id = l.location_id
        WHERE h.start_date <= :end_date
          AND h.end_date >= :start_date
          AND (h.location_id IS NULL' . ($locationId ? ' OR h.location_id = :loc_id' : '') . ')
        ORDER BY h.location_id IS NULL DESC, h.start_date ASC
        LIMIT 1
    ';

    $params = [
        'start_date' => $startDate,
        'end_date'   => $endDate,
    ];
    if ($locationId) {
        $params['loc_id'] = $locationId;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/**
 * Expand all company holidays overlapping a date range into an associative map keyed by YYYY-MM-DD.
 */
function getCompanyHolidaysByDay(
    PDO $pdo,
    string $rangeStart,
    string $rangeEnd,
    ?int $locationId = null
): array {
    $sql = '
        SELECT h.*, l.location_name
        FROM company_holidays h
        LEFT JOIN locations l ON h.location_id = l.location_id
        WHERE h.start_date <= :end_date
          AND h.end_date >= :start_date
          AND (h.location_id IS NULL' . ($locationId ? ' OR h.location_id = :loc_id' : '') . ')
        ORDER BY h.start_date ASC
    ';

    $params = [
        'start_date' => $rangeStart,
        'end_date'   => $rangeEnd,
    ];
    if ($locationId) {
        $params['loc_id'] = $locationId;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $byDay = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $h) {
        $s = max($rangeStart, (string)$h['start_date']);
        $e = min($rangeEnd, (string)$h['end_date']);

        $iter = DateTimeImmutable::createFromFormat('Y-m-d', $s);
        $endObj = DateTimeImmutable::createFromFormat('Y-m-d', $e);
        if ($iter && $endObj) {
            while ($iter <= $endObj) {
                $byDay[$iter->format('Y-m-d')][] = $h;
                $iter = $iter->modify('+1 day');
            }
        }
    }

    return $byDay;
}
