<?php
require_once __DIR__ . '/auth.php';

header('Content-Type: application/json');

if (!$isCDO) {
    echo json_encode([
        'success' => false,
        'message' => 'Unauthorized. Only CDO users can approve reports.'
    ]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode([
        'success' => false,
        'message' => 'Invalid request method.'
    ]);
    exit;
}

$table = trim($_POST['table'] ?? '');
$tokenId = trim($_POST['token_id'] ?? '');
$reportDate = trim($_POST['report_date'] ?? '');
$shiftId = intval($_POST['shift_id'] ?? 0);
$categoryId = intval($_POST['category_id'] ?? 0);
$reportId = intval($_POST['report_id'] ?? 0);

require_once __DIR__ . '/../includes/MachineReports.php';
if ($table === 'mcc_machine_report') {
    try {
        if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'CDO') throw new RuntimeException('Only CDO users can approve inspections.');
        if (empty($_SESSION['machine_csrf']) || !hash_equals($_SESSION['machine_csrf'], (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Session expired. Refresh and try again.');
        (new MachineReports($pdo))->approve((int)$stationId, MachineReports::type((string)($_POST['report_type'] ?? '')), $tokenId);
        echo json_encode(['success' => true, 'isApproved' => 1]);
    } catch (InvalidArgumentException|RuntimeException $e) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e instanceof PDOException ? 'Could not approve the inspection.' : $e->getMessage()]);
    }
    exit;
}

$allowedTables = [
    'mcc_chemical_report',
    'dc_mcc_chemical_report',
    'dc_mcc_report',
    'mcc_cleanliness_report',
    'mcc_intensive_chemical_report',
    'mcc_intensive_pantry_chemical_report',
    'mcc_intensive_pantry_report',
    'mcc_intensive_scorecard_2_report',
    'mcc_intensive_scorecard_report',
    'mcc_manpower_log',
    'mcc_normal_chemical_report',
    'mcc_normal_scorecard_report',
    'mcc_photo_report',
    'mcc_prt_chemical_report',
    'mcc_prt_scorecard_report',
    'mcc_surprise_reports',
    'mcc_vb_chemical_report',
    'mcc_vb_scorecard_report'
];

if (!in_array($table, $allowedTables)) {
    echo json_encode([
        'success' => false,
        'message' => 'Invalid report table.'
    ]);
    exit;
}

try {
    if (!empty($tokenId)) {
        // Simple and robust: update all rows matching this token_id
        $stmt = $pdo->prepare("UPDATE `$table` SET isApproved = 1 WHERE token_id = :token_id");
        $stmt->execute([
            'token_id' => $tokenId
        ]);
    } elseif (!empty($reportDate)) {
        $where = "report_date = :report_date";
        $params = [
            'report_date' => $reportDate
        ];
        if ($stationId) {
            $where .= " AND station_id = :station_id";
            $params['station_id'] = $stationId;
        }
        if ($categoryId > 0) {
            $where .= " AND category_id = :category_id";
            $params['category_id'] = $categoryId;
        }
        if ($shiftId > 0) {
            $where .= " AND shift_id = :shift_id";
            $params['shift_id'] = $shiftId;
        }
        $stmt = $pdo->prepare("UPDATE `$table` SET isApproved = 1 WHERE $where");
        $stmt->execute($params);
    } elseif ($reportId > 0) {
        $stmt = $pdo->prepare("UPDATE `$table` SET isApproved = 1 WHERE id = :id");
        $stmt->execute([
            'id' => $reportId
        ]);
    } else {
        echo json_encode([
            'success' => false,
            'message' => 'Missing report token_id or identifier.'
        ]);
        exit;
    }

    echo json_encode([
        'success' => true,
        'isApproved' => 1,
        'message' => 'Report approved successfully!'
    ]);
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
