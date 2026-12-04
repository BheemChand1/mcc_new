<?php
// Render the shared view without authentication bootstraps or database access.
require_once __DIR__ . '/../includes/machine_config.php';
function resolveAuditorSignature($pdo, $actor) { return null; }
$source = file_get_contents(__DIR__ . '/../includes/machine_report_page.php');
$start = strpos($source, '<style>');
$end = strrpos($source, "<?php include \$machineDashboardDir . '/footer.php'; ?>");
if ($start === false || $end === false) throw new RuntimeException('Shared view boundaries missing.');
$markup = substr($source, $start, $end - $start);
$checks = 0;
function viewCheck(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}
viewCheck(!str_contains($source, '$machineService->save('), 'Dashboard must not save machine usage.');
viewCheck(str_contains($source, 'Machine reports are read-only.'), 'Dashboard rejects non-approval POST actions.');
$mh = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
$pdo = null; $machineDashboardDir = __DIR__ . '/../cdo-dashboard'; $machineStation = 1;
$stationName = 'Test Station'; $railwayName = 'Test Railway'; $divisionName = 'Test Division';
$contractorName = 'Test Contractor'; $machineError = ''; $machineMessage = '';
$fromDate = $toDate = '2026-12-04'; $_SESSION['machine_csrf'] = 'test-csrf';
foreach (machineTypes() as $machineType => $machineInfo) {
    foreach (['CDO', 'EDITOR', 'AUDITOR', 'VIEWER'] as $machineRole) {
        foreach ([false, true] as $complete) {
            $machineSheets = [[
                'token_id' => 'MCH-' . $machineType . '-long-token-123456789',
                'report_date' => '2026-12-04', 'train_no' => $machineType === 'DC' ? null : '12601',
                'shift_id' => null, 'auditor_name' => 'Auditor <One>', 'audit_by' => 10,
                'is_complete' => $complete, 'isApproved' => false, 'score' => 50, 'penalty' => 100,
                'rows' => [
                    ['machine_id' => 1, 'machine_no' => 'M1', 'machine_name' => 'Machine <One>', 'required' => true, 'used_status' => $complete ? 'Y' : null, 'penalty' => 0],
                    ['machine_id' => 2, 'machine_no' => 'M2', 'machine_name' => 'Machine Two', 'required' => true, 'used_status' => $complete ? 'N' : null, 'penalty' => $complete ? 100 : 0],
                ],
            ]];
            ob_start(); eval('?>' . $markup); $html = ob_get_clean();
            viewCheck(!str_contains($html, '<select') && !str_contains($html, 'Save Changes'), 'Usage must be read-only for every role/type.');
            viewCheck(str_contains($html, 'class="machine-report-token"') && str_contains($html, 'class="machine-report-heading"'), 'Token belongs in report heading.');
            viewCheck(str_contains($html, 'Machine &lt;One&gt;') && str_contains($html, 'Auditor &lt;One&gt;'), 'Report values must be escaped.');
            viewCheck(!str_contains($html, '<strong>Shift:</strong>'), 'Unset shift must not clutter metadata.');
            viewCheck(str_contains($html, 'name="approve_machine"') === ($machineRole === 'CDO' && $complete), 'Only CDO can approve completed reports.');
            viewCheck(str_contains($html, 'onclick="window.print()"') === ($machineRole !== 'VIEWER'), 'Viewer must not see Print.');
            viewCheck(str_contains($html, '>Targets</a>') === ($machineRole !== 'VIEWER'), 'Viewer must not see Targets.');
            viewCheck($complete || str_contains($html, 'Not entered'), 'Unanswered usage must remain Not entered.');
        }
    }
    foreach (['cdo-dashboard', 'auditor', 'editor'] as $dashboard) {
        $route = file_get_contents(__DIR__ . '/../' . $dashboard . '/' . $machineInfo['file']);
        viewCheck(str_contains($route, 'includes/machine_report_page.php'), 'Every machine route must use shared view.');
    }
}
echo 'PASS: ' . $checks . ' machine report view checks; no database connection.' . PHP_EOL;
