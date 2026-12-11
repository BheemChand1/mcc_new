<?php
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once '../../../connection.php';
global $pdo;

// Support both POST (JSON or urlencoded) and GET
$data = json_decode(file_get_contents("php://input"), true);
if (empty($data)) {
    $data = array_merge($_POST, $_GET);
}

$stationId = isset($data['station_id']) ? intval($data['station_id']) : null;
$reportDate = isset($data['date']) ? trim($data['date']) : date('Y-m-d');

if ($stationId === null || $stationId <= 0) {
    http_response_code(400);
    echo json_encode([
        "status" => "error",
        "message" => "station_id parameter is required and must be a valid positive integer."
    ]);
    exit();
}

try {
    // Fetch shifts for the station
    $shiftsStmt = $pdo->prepare("
        SELECT id AS shift_id, shift AS shift_name 
        FROM dc_mcc_shifts 
        WHERE station_id = :station_id
        ORDER BY id ASC
    ");
    $shiftsStmt->execute(['station_id' => $stationId]);
    $shifts = $shiftsStmt->fetchAll(PDO::FETCH_ASSOC);

    // Status is initialized as 0. Report completion is handled separately.
    $updatedShifts = [];
    foreach ($shifts as $s) {
        $s['status'] = 0;
        $updatedShifts[] = $s;
    }

    http_response_code(200);
    echo json_encode([
        "status" => "success",
        "station_id" => $stationId,
        "date" => $reportDate,
        "shifts" => $updatedShifts
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "Database error: " . $e->getMessage()
    ]);
}
?>
