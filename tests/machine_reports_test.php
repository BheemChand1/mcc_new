<?php
/** Integration tests: deliberately restricted to a disposable localhost MariaDB on port 33316. */
require_once __DIR__ . '/../includes/MachineReports.php';
function applyMachineMigration(PDO $pdo, string $migration = '20261204_shared_machines.sql'): void {
    $delimiter = ';'; $statement = '';
    foreach (file(__DIR__ . '/../database/migrations/' . $migration) as $line) {
        if (preg_match('/^DELIMITER\s+(\S+)/', trim($line), $match)) { $delimiter = $match[1]; continue; }
        $statement .= $line;
        if (str_ends_with(rtrim($statement), $delimiter)) {
            $pdo->exec(substr(rtrim($statement), 0, -strlen($delimiter)));
            $statement = '';
        }
    }
    if (trim($statement) !== '') throw new RuntimeException('Incomplete migration statement.');
}
$dsn = getenv('MCC_MACHINE_TEST_DSN');
if ($dsn !== 'mysql:host=127.0.0.1;port=33316;charset=utf8mb4') {
    fwrite(STDERR, 'Set MCC_MACHINE_TEST_DSN to the disposable localhost server on port 33316.' . PHP_EOL); exit(1);
}
$pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$database = 'mcc_machine_test_' . bin2hex(random_bytes(6));
$pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$pdo->exec("USE `$database`");
$pdo->exec('CREATE TABLE other_module_data (id INT PRIMARY KEY)');
$pdo->exec('INSERT INTO other_module_data VALUES (1)');
// Simulate the 24 old tables, including their machine and shift dependencies.
foreach (['mcc_normal', 'mcc_intensive', 'mcc_intensive_pantry', 'mcc_prt', 'mcc_vb', 'dc_mcc'] as $prefix) {
    $pdo->exec("CREATE TABLE {$prefix}_machine_param (id INT PRIMARY KEY, station_id INT, machine_no VARCHAR(100), machine_name VARCHAR(255))");
    $pdo->exec("CREATE TABLE {$prefix}_machine_shifts (id INT PRIMARY KEY)");
    $pdo->exec("CREATE TABLE {$prefix}_machine_target (id INT PRIMARY KEY, machine_id INT, shift_id INT, FOREIGN KEY (machine_id) REFERENCES {$prefix}_machine_param(id), FOREIGN KEY (shift_id) REFERENCES {$prefix}_machine_shifts(id))");
    $pdo->exec("CREATE TABLE {$prefix}_machine_report (id INT PRIMARY KEY, parameter_id INT, shift_id INT, FOREIGN KEY (parameter_id) REFERENCES {$prefix}_machine_param(id), FOREIGN KEY (shift_id) REFERENCES {$prefix}_machine_shifts(id))");
    $pdo->exec("INSERT INTO {$prefix}_machine_param VALUES (1,1,'M1','Machine One'), (2,1,'M2','Machine Two'); INSERT INTO {$prefix}_machine_shifts VALUES (1); INSERT INTO {$prefix}_machine_target VALUES (1,1,1); INSERT INTO {$prefix}_machine_report VALUES (1,1,1)");
    if ($prefix === 'mcc_normal') $pdo->exec("INSERT INTO {$prefix}_machine_param VALUES (3,2,'M1','Other Station Machine')");
}
applyMachineMigration($pdo);
applyMachineMigration($pdo);
$service = new MachineReports($pdo);
$checks = 0;
function expect(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    $checks++;
}
function rejected(callable $operation, string $message): void {
    try { $operation(); } catch (InvalidArgumentException|RuntimeException $e) { expect(true, $message); return; }
    throw new RuntimeException('FAIL: expected rejection: ' . $message);
}
expect((int)$pdo->query('SELECT COUNT(*) FROM mcc_machine')->fetchColumn() === 13, 'all old machines imported once with their station and type');
expect(count($service->machines(1, 'NORMAL')) === 2, 'inventory station and type isolation');
expect(count($service->machines(2, 'NORMAL')) === 1, 'old station association preserved');
$vbMachineId = (int)$service->machines(1, 'VB')[0]['machine_id'];
$wrongTypeTargets = [$vbMachineId => ['is_required' => '1', 'penalty_amount' => '1']];
rejected(fn() => $service->saveTargets(1, 'NORMAL', '2026-12-01', null, $wrongTypeTargets), 'machine of another report type cannot receive normal targets');
$targets = [1 => ['is_required' => '1', 'penalty_amount' => '100'], 2 => ['is_required' => '1', 'penalty_amount' => '200']];
$service->saveTargets(1, 'NORMAL', '2026-12-01', null, $targets);
$payload = ['token_id' => 'TRAIN-A', 'train_no' => '12601', 'report_date' => '2026-12-04', 'values' => [['machine_id' => 1, 'operated' => 'Y'], ['machine_id' => 2, 'operated' => 'N']]];
rejected(fn() => $service->save(1, 'NORMAL', $payload, 10, 'CDO', false), 'dashboard cannot create a new machine report');
expect((int)$pdo->query('SELECT COUNT(*) FROM mcc_machine_report')->fetchColumn() === 0, 'blocked dashboard creation stores no rows');
expect($service->save(1, 'NORMAL', $payload, 10, 'AUDITOR') === 'TRAIN-A', 'first train saves');
expect($service->save(1, 'NORMAL', $payload, 10, 'AUDITOR', false) === 'TRAIN-A', 'dashboard can still edit an existing report');
$second = $payload; $second['token_id'] = 'TRAIN-B'; $second['train_no'] = '12602'; $second['values'][1]['operated'] = 'Y';
$service->save(1, 'NORMAL', $second, 11, 'AUDITOR');
$sheets = $service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04');
expect(count($sheets) === 2, 'two trains on same day stay separate');
expect($sheets[0]['score'] === 50.0 && $sheets[0]['penalty'] === 200.0, 'score and N penalty');
expect(count($service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04', 10)) === 1, 'auditor only sees own inspection');
expect(!$service->sheets(2, 'NORMAL', '2026-12-04', '2026-12-04'), 'station report isolation');
$service->save(1, 'NORMAL', $payload, 10, 'AUDITOR');
expect((int)$pdo->query("SELECT COUNT(*) FROM mcc_machine_report WHERE token_id = 'TRAIN-A'")->fetchColumn() === 2, 'retry does not duplicate rows');
rejected(fn() => $service->save(1, 'NORMAL', $payload, 11, 'AUDITOR'), 'another auditor cannot overwrite inspection');
rejected(fn() => $service->save(1, 'NORMAL', $payload, 10, 'VIEWER'), 'viewer cannot submit');
$invalid = $payload; $invalid['train_no'] = '';
rejected(fn() => $service->save(1, 'NORMAL', $invalid, 10, 'AUDITOR'), 'train is required outside DC');
$invalid = $payload; $invalid['train_no'] = 'OTHER';
rejected(fn() => $service->save(1, 'NORMAL', $invalid, 10, 'AUDITOR'), 'token cannot move to another train');
$invalid = $payload; $invalid['values'][1]['machine_id'] = 3;
rejected(fn() => $service->save(1, 'NORMAL', $invalid, 10, 'AUDITOR'), 'cross-station machine rejected');
$invalid = $payload; $invalid['values'][1]['operated'] = 'MAYBE';
rejected(fn() => $service->save(1, 'NORMAL', $invalid, 10, 'AUDITOR'), 'invalid status rejected');
$invalid = $payload; $invalid['values'][1]['machine_id'] = 1;
rejected(fn() => $service->save(1, 'NORMAL', $invalid, 10, 'AUDITOR'), 'duplicate machine rejected');
$invalid = $payload; $invalid['token_id'] = 'INCOMPLETE'; array_pop($invalid['values']);
rejected(fn() => $service->save(1, 'NORMAL', $invalid, 10, 'AUDITOR'), 'missing required machine rejected');
expect((int)$pdo->query("SELECT COUNT(*) FROM mcc_machine_report WHERE token_id = 'INCOMPLETE'")->fetchColumn() === 0, 'failed inspection rolls back');
$service->saveTargets(1, 'NORMAL', '2026-12-03', null, [1 => ['is_required' => '1', 'penalty_amount' => '500'], 2 => ['is_required' => '1', 'penalty_amount' => '700']]);
$service->save(1, 'NORMAL', $payload, 10, 'AUDITOR');
$sheet = $service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04')[0];
expect($sheet['penalty'] === 700.0, 'penalty is recalculated from the target applicable to the report date');
$service->saveTargets(1, 'NORMAL', '2026-12-10', null, [1 => ['is_required' => '1', 'penalty_amount' => '900'], 2 => ['is_required' => '1', 'penalty_amount' => '1000']]);
expect($service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04')[0]['penalty'] === 700.0, 'future target does not change an earlier report');
$service->saveTargets(1, 'NORMAL', '2026-12-03', null, [2 => ['is_required' => '0', 'penalty_amount' => '700']]);
$recalculated = $service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04')[0];
expect($recalculated['score'] === 100.0 && $recalculated['penalty'] === 0.0, 'required status is calculated from targets, not stored in reports');
$service->saveTargets(1, 'NORMAL', '2026-12-03', null, [2 => ['is_required' => '1', 'penalty_amount' => '700']]);
$service->saveTargets(1, 'NORMAL', '2026-12-02', null, $targets);
expect($service->targets(1, 'NORMAL', '2026-12-02', null)[2]['effective_to'] === '2026-12-02', 'backdated version ends before next target');
expect((float)$service->targets(1, 'NORMAL', '2026-12-04', null)[2]['penalty_amount'] === 700.0, 'latest effective target resolves');
$service->saveTargets(1, 'NORMAL', '2026-12-01', 2, [1 => ['is_required' => '0', 'penalty_amount' => '0']]);
expect((int)$service->targets(1, 'NORMAL', '2026-12-04', 2)[1]['is_required'] === 0, 'shift override wins over general target');
expect((int)$service->targets(1, 'NORMAL', '2026-12-04', null)[1]['is_required'] === 1, 'optional shift leaves general targets intact');
rejected(fn() => MachineReports::shift(4), 'shift outside 1 to 3 rejected');
rejected(fn() => MachineReports::date('2026-02-30'), 'invalid date rejected');
rejected(fn() => $service->saveTargets(1, 'NORMAL', '2026-12-01', null, [1 => ['is_required' => '1', 'penalty_amount' => '-1']]), 'negative penalty rejected');
rejected(fn() => $service->saveTargets(1, 'NORMAL', '2026-12-01', null, [3 => ['is_required' => '1', 'penalty_amount' => '1']]), 'cross-station target rejected');
$service->approve(1, 'NORMAL', 'TRAIN-A');
$service->approve(1, 'NORMAL', 'TRAIN-A');
expect($service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04')[0]['isApproved'] === true, 'approval scoped to inspection');
expect($service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04')[1]['isApproved'] === false, 'other train stays pending');
rejected(fn() => $service->save(1, 'NORMAL', $payload, 10, 'EDITOR'), 'approved inspection cannot be edited');
rejected(fn() => $service->approve(2, 'NORMAL', 'TRAIN-A'), 'cross-station approval rejected');
foreach (['INTENSIVE','PANTRY','PRT','VB','DC'] as $type) {
    $typedMachines = $service->machines(1, $type);
    $typedTargets = [];
    foreach ($typedMachines as $i => $machine) $typedTargets[$machine['machine_id']] = ['is_required' => '1', 'penalty_amount' => (string)(100 * ($i + 1))];
    $service->saveTargets(1, $type, '2026-12-01', null, $typedTargets);
    $data = $payload; $data['token_id'] = 'SHARED-TOKEN';
    foreach ($data['values'] as $i => &$value) $value['machine_id'] = $typedMachines[$i]['machine_id'];
    unset($value);
    if ($type === 'DC') { unset($data['train_no']); $data['shift_id'] = 3; }
    $service->save(1, $type, $data, 10, 'AUDITOR');
    $sheet = $service->sheets(1, $type, '2026-12-04', '2026-12-04')[0];
    expect($sheet['score'] === 50.0, $type . ' report type isolation');
    if ($type === 'DC') expect($sheet['train_no'] === null && (int)$sheet['shift_id'] === 3, 'DC supports no train and optional shift');
}
$summary = $service->summary(1, 'NORMAL', '2026-12-01', '2026-12-31');
expect($summary['score'] === 75.0 && $summary['penalty'] === 700.0, 'summary uses date-effective targets and is weighted by machine uses');
$tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
sort($tables);
expect($tables === ['mcc_machine', 'mcc_machine_report', 'mcc_machine_target', 'other_module_data'], 'cleanup removes all 24 old tables and keeps the three new tables');
expect((int)$pdo->query('SELECT COUNT(*) FROM other_module_data')->fetchColumn() === 1, 'cleanup keeps unrelated module data');
$rowCount = (int)$pdo->query('SELECT COUNT(*) FROM mcc_machine_report')->fetchColumn();
applyMachineMigration($pdo);
expect((int)$pdo->query('SELECT COUNT(*) FROM mcc_machine_report')->fetchColumn() === $rowCount, 'reapplying setup preserves new report data');
$reportColumns = $pdo->query('SHOW COLUMNS FROM mcc_machine_report')->fetchAll(PDO::FETCH_COLUMN);
expect(!array_intersect(['target_id', 'is_required', 'penalty_amount'], $reportColumns), 'fresh report schema does not contain target or penalty columns');

// Simulate a report table created by the previous schema, including its constraints.
$pdo->exec('ALTER TABLE mcc_machine_report ADD COLUMN target_id BIGINT UNSIGNED NULL, ADD COLUMN is_required TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN penalty_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00, ADD CONSTRAINT fk_shared_report_target FOREIGN KEY (target_id) REFERENCES mcc_machine_target(id), ADD CONSTRAINT chk_report_penalty CHECK (penalty_amount >= 0)');
$pdo->exec('UPDATE mcc_machine_report SET is_required = 0, penalty_amount = 9999');
expect($service->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04')[0]['penalty'] === 700.0, 'obsolete report penalty values are ignored');
$targetCount = (int)$pdo->query('SELECT COUNT(*) FROM mcc_machine_target')->fetchColumn();
applyMachineMigration($pdo, '20261204_machine_report_remove_target_columns.sql');
applyMachineMigration($pdo, '20261204_machine_report_remove_target_columns.sql');
$reportColumns = $pdo->query('SHOW COLUMNS FROM mcc_machine_report')->fetchAll(PDO::FETCH_COLUMN);
expect(!array_intersect(['target_id', 'is_required', 'penalty_amount'], $reportColumns), 'upgrade removes all three columns and is safe to repeat');
expect((int)$pdo->query('SELECT COUNT(*) FROM mcc_machine_report')->fetchColumn() === $rowCount, 'column removal preserves all report rows');
expect((int)$pdo->query('SELECT COUNT(*) FROM mcc_machine_target')->fetchColumn() === $targetCount, 'column removal preserves target settings');
expect($service->summary(1, 'NORMAL', '2026-12-01', '2026-12-31')['penalty'] === 700.0, 'summary works after report columns are removed');

// Upgrade the earlier untyped master while preserving new-system inspections.
$upgradeDatabase = $database . '_upgrade';
$pdo->exec("CREATE DATABASE `$upgradeDatabase` CHARACTER SET utf8mb4");
$pdo->exec("USE `$upgradeDatabase`");
$schema = explode('-- Copy and validate ALL', file_get_contents(__DIR__ . '/../database/migrations/20261204_shared_machines.sql'))[0];
$masterBoundary = strpos($schema, 'CREATE TABLE IF NOT EXISTS mcc_machine_target');
$oldMaster = substr($schema, 0, $masterBoundary);
$oldMaster = preg_replace("/    report_type ENUM[^\n]*\n/", '', $oldMaster);
$oldMaster = str_replace('(station_id, report_type, machine_no)', '(station_id, machine_no)', $oldMaster);
$oldMaster = str_replace('(station_id, report_type, is_active)', '(station_id, is_active)', $oldMaster);
$pdo->exec($oldMaster . substr($schema, $masterBoundary));
$pdo->exec("INSERT INTO mcc_machine (station_id, machine_no, machine_name) VALUES (1,'UPGRADE-1','Existing Machine')");
$pdo->exec("INSERT INTO mcc_machine_target (station_id, report_type, machine_id, is_required, penalty_amount, effective_from) VALUES (1,'NORMAL',1,1,100,'2026-12-01'),(1,'VB',1,1,200,'2026-12-01')");
$pdo->exec("INSERT INTO mcc_machine_report (station_id, report_type, token_id, train_no, machine_id, used_status, report_date) VALUES (1,'NORMAL','UPGRADE-N','12601',1,'N','2026-12-04'),(1,'VB','UPGRADE-VB','20607',1,'N','2026-12-04')");
applyMachineMigration($pdo);
$upgradeService = new MachineReports($pdo);
expect(count($upgradeService->machines(1, 'NORMAL')) === 1 && count($upgradeService->machines(1, 'VB')) === 1, 'untyped master splits into the correct report types');
expect($upgradeService->sheets(1, 'NORMAL', '2026-12-04', '2026-12-04')[0]['penalty'] === 100.0, 'upgrade preserves normal report references');
expect($upgradeService->sheets(1, 'VB', '2026-12-04', '2026-12-04')[0]['penalty'] === 200.0, 'upgrade preserves VB report references');

// A bad inventory must never reach the destructive cleanup statements.
$conflictDatabase = $database . '_conflict';
$pdo->exec("CREATE DATABASE `$conflictDatabase` CHARACTER SET utf8mb4");
$pdo->exec("USE `$conflictDatabase`");
$pdo->exec("CREATE TABLE mcc_normal_machine_param (id INT, station_id INT, machine_no VARCHAR(100), machine_name VARCHAR(255))");
$pdo->exec("INSERT INTO mcc_normal_machine_param VALUES (1,1,'DUP','First Name'),(2,1,'DUP','Different Name')");
$pdo->exec('CREATE TABLE mcc_normal_machine_report (id INT)');
$pdo->exec('INSERT INTO mcc_normal_machine_report VALUES (1)');
rejected(fn() => applyMachineMigration($pdo), 'conflicting old inventory stops migration');
expect((int)$pdo->query('SELECT COUNT(*) FROM mcc_normal_machine_param')->fetchColumn() === 2, 'failed import keeps old machines');
expect((int)$pdo->query('SELECT COUNT(*) FROM mcc_normal_machine_report')->fetchColumn() === 1, 'failed import does not delete old reports');
echo 'PASS: ' . $checks . ' integration checks against MariaDB; isolated database ' . $database . PHP_EOL;
