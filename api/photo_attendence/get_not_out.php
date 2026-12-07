<?php
date_default_timezone_set('Asia/Kolkata');

/**
 * Return employees who have punched IN but have not punched OUT.
 *
 * GET/POST /api/photo_attendence/get_not_out.php
 * Parameters:
 *   - station_id: required positive integer
 *   - from_date: required YYYY-MM-DD
 *   - till_date: required YYYY-MM-DD
 */

ob_start();
ini_set('display_errors', '0');
error_reporting(0);

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');

function jsonResponse(int $status, array $payload): void
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    jsonResponse(200, ['status' => 'success', 'message' => 'OK']);
}

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
    jsonResponse(405, ['status' => 'error', 'message' => 'GET or POST method required.']);
}

try {
    require_once __DIR__ . '/../../connection.php';
    global $pdo;

    $data = $_GET;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $data = $_POST;
        if (empty($data)) {
            $decoded = json_decode(file_get_contents('php://input'), true);
            if (is_array($decoded)) {
                $data = $decoded;
            }
        }
    }

    $stationId = filter_var($data['station_id'] ?? null, FILTER_VALIDATE_INT);
    $fromDate = trim((string)($data['from_date'] ?? ''));
    $tillDate = trim((string)($data['till_date'] ?? ''));

    $dateIsValid = static function (string $date): bool {
        $parsed = DateTime::createFromFormat('!Y-m-d', $date);
        return $parsed !== false && $parsed->format('Y-m-d') === $date;
    };

    if ($stationId === false || $stationId < 1) {
        jsonResponse(400, ['status' => 'error', 'message' => 'station_id is required and must be a positive integer.']);
    }
    if (!$dateIsValid($fromDate) || !$dateIsValid($tillDate)) {
        jsonResponse(400, ['status' => 'error', 'message' => 'from_date and till_date must use YYYY-MM-DD format.']);
    }
    if ($fromDate > $tillDate) {
        jsonResponse(400, ['status' => 'error', 'message' => 'from_date cannot be later than till_date.']);
    }

    $sql = <<<'SQL'
SELECT
    p.id AS attendance_id,
    p.station_id,
    p.employee_id,
    COALESCE(e.full_name, p.employee_name, p.employee_id) AS employee_name,
    COALESCE(e.designation, 'Staff') AS designation,
    p.process,
    p.attendance_date,
    p.in_time,
    p.in_location,
    p.in_lat,
    p.in_long,
    p.in_photo
FROM mcc_photo_attendance p
LEFT JOIN mcc_employee e ON e.employee_id = p.employee_id
WHERE p.station_id = :station_id
  AND p.attendance_date BETWEEN :from_date AND :till_date
  AND p.in_time IS NOT NULL
  AND p.out_time IS NULL
ORDER BY p.attendance_date ASC, p.in_time ASC, p.id ASC
SQL;

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'station_id' => $stationId,
        'from_date' => $fromDate,
        'till_date' => $tillDate,
    ]);
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

    jsonResponse(200, [
        'status' => 'success',
        'station_id' => (int)$stationId,
        'from_date' => $fromDate,
        'till_date' => $tillDate,
        'count' => count($employees),
        'employees' => $employees,
    ]);
} catch (Throwable $e) {
    jsonResponse(500, ['status' => 'error', 'message' => 'Unable to fetch open attendance records.']);
}
