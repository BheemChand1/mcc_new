<?php
require_once __DIR__ . '/../connection.php';
require_once __DIR__ . '/MachineReports.php';
require_once __DIR__ . '/../api/datetime_logic/railway_date.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
if (session_status() === PHP_SESSION_NONE) session_start();
try {
    if (empty($_SESSION['user_id']) || empty($_SESSION['station_id'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Log in and retain the session cookie to use train-wise machine reports.']);
        exit;
    }
    $data = json_decode(file_get_contents('php://input'), true);
    if (!is_array($data)) $data = [];
    $data = array_replace($_GET, $_POST, $data);
    $station = (int)$_SESSION['station_id'];
    if (isset($data['station_id']) && (int)$data['station_id'] !== $station) throw new RuntimeException('Station does not match your account.');
    $type = MachineReports::type($machineType ?? (string)($data['report_type'] ?? ''));
    $date = MachineReports::date(getRailwayOperatingDate($data['report_date'] ?? $data['date'] ?? null));
    $shift = MachineReports::shift($data['shift_id'] ?? null);
    $role = strtoupper($_SESSION['role'] ?? '');
    $service = new MachineReports($pdo);
    $owner = $role === 'AUDITOR' ? (int)$_SESSION['user_id'] : null;
    if (!in_array($role, ['CDO', 'EDITOR', 'AUDITOR', 'VIEWER'], true)) throw new RuntimeException('This account cannot access machine reports.');
    if ($machineApiAction === 'submit') {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo json_encode(['status' => 'error', 'message' => 'Use POST to submit a machine inspection.']);
            exit;
        }
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) throw new InvalidArgumentException('Submit machine inspections as application/json.');
        $data['report_date'] = $date;
        $data['auditor_name'] = $_SESSION['user_name'] ?? $_SESSION['username'] ?? '';
        $token = $service->save($station, $type, $data, (int)$_SESSION['user_id'], $role);
        echo json_encode(['status' => 'success', 'token_id' => $token, 'report_type' => $type, 'report_date' => $date, 'message' => 'Machine inspection saved.']);
    } elseif ($machineApiAction === 'parameters') {
        $targets = $service->targets($station, $type, $date, $shift);
        $token = trim((string)($data['token_id'] ?? ''));
        $existing = null;
        foreach ($service->sheets($station, $type, $date, $date, $owner) as $sheet) if ($sheet['token_id'] === $token) $existing = $sheet;
        $recorded = $existing ? array_column($existing['rows'], null, 'machine_id') : [];
        $machines = [];
        $inventory = $existing ? array_map(static fn($row) => ['machine_id' => $row['machine_id'], 'machine_no' => $row['machine_no'], 'machine_name' => $row['machine_name'], 'report_type' => $type], $existing['rows']) : $service->machines($station, $type);
        foreach ($inventory as $machine) {
            $id = $machine['machine_id']; $target = $targets[$id] ?? [];
            $row = $recorded[$id] ?? [];
            $machines[] = $machine + ['nominated' => !empty($row['is_required'] ?? $target['is_required'] ?? 0) ? 'Y' : 'N', 'penalty_amount' => $row['penalty_amount'] ?? $target['penalty_amount'] ?? '0.00', 'operated' => $row['used_status'] ?? null];
        }
        echo json_encode(['status' => 'success', 'meta' => ['station_id' => $station, 'report_type' => $type, 'report_date' => $date, 'shift_id' => $existing['shift_id'] ?? $shift, 'token_id' => $token ?: null, 'train_no' => $existing['train_no'] ?? $data['train_no'] ?? null], 'machines' => $machines]);
    } elseif ($machineApiAction === 'list') {
        $sheets = $service->sheets($station, $type, $date, $date, $owner);
        foreach ($sheets as &$sheet) unset($sheet['rows']);
        unset($sheet);
        $trains = [];
        if ($type !== 'DC') {
            $q = $pdo->prepare('SELECT train_id, train_no FROM mcc_trains WHERE station_id = ? ORDER BY train_no');
            $q->execute([$station]); $trains = $q->fetchAll(PDO::FETCH_ASSOC);
        }
        echo json_encode(['status' => 'success', 'workflow' => $type === 'DC' ? 'depot_inspection' : 'train_inspection', 'station_id' => $station, 'report_type' => $type, 'report_date' => $date, 'inspections' => $sheets, 'trains' => $trains, 'optional_shifts' => [1,2,3]]);
    } else throw new InvalidArgumentException('Invalid machine API action.');
} catch (InvalidArgumentException $e) {
    http_response_code(400); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
} catch (PDOException $e) {
    error_log('Shared machine API: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['status' => 'error', 'message' => 'Machine data could not be saved or loaded.']);
} catch (RuntimeException $e) {
    http_response_code(403); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
exit;
