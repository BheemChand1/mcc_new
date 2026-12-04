<?php
require_once __DIR__ . '/../api/_shared/MachineInspection.php';
$dsn = getenv('MCC_MACHINE_TEST_DSN');
if ($dsn !== 'mysql:host=127.0.0.1;port=33316;charset=utf8mb4') {
    fwrite(STDERR, 'Use the disposable localhost MariaDB on port 33316.' . PHP_EOL); exit(1);
}
session_save_path(sys_get_temp_dir());
session_start();
$pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$database = 'mcc_machine_api_test_' . bin2hex(random_bytes(6));
$pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
$pdo->exec("USE `$database`");
$schema = explode('-- Copy and validate ALL', file_get_contents(__DIR__ . '/../database/migrations/20261204_shared_machines.sql'))[0];
$pdo->exec($schema);
$pdo->exec("INSERT INTO mcc_machine (station_id, report_type, machine_no, machine_name) VALUES (1,'NORMAL','M1','Machine One'),(1,'NORMAL','M2','Machine Two'),(2,'NORMAL','M1','Other Station'),(1,'VB','V1','VB Machine')");
$pdo->exec("INSERT INTO mcc_machine_report (station_id, report_type, token_id, train_no, machine_id, used_status, report_date, audit_by) VALUES (1,'NORMAL','KEEP','12601',1,'Y','2026-12-01',10)");
$pdo->exec("ALTER TABLE mcc_machine_report MODIFY used_status ENUM('Y','N') NOT NULL");
$pdo->exec(file_get_contents(__DIR__ . '/../database/migrations/20261204_machine_report_nullable_status.sql'));
$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    $checks++;
}
function throwsAs(callable $operation, string $class, string $message): void {
    try { $operation(); } catch (Throwable $e) { check($e instanceof $class, $message . ': ' . get_class($e)); return; }
    throw new RuntimeException('FAIL: expected rejection: ' . $message);
}
$reports = new MachineReports($pdo);
$api = new MachineInspection($pdo);
$reports->saveTargets(1, 'NORMAL', '2026-12-01', null, [1 => ['is_required' => '1', 'penalty_amount' => '100'], 2 => ['is_required' => '1', 'penalty_amount' => '200']]);
check($pdo->query("SELECT used_status FROM mcc_machine_report WHERE token_id = 'KEEP'")->fetchColumn() === 'Y', 'nullable migration keeps existing answers');
$request = ['train_no' => '12601', 'token_id' => 'MOBILE-1', 'report_date' => '2026-12-04'];
$created = $api->create(1, 'NORMAL', $request, 10, 'AUDITOR', 'Auditor One');
check($created['created'] && $created['machine_count'] === 2, 'create inserts the station/type machine set');
check((int)$pdo->query("SELECT COUNT(*) FROM mcc_machine_report WHERE token_id = 'MOBILE-1' AND used_status IS NULL")->fetchColumn() === 2, 'new machine rows are NULL, not Y or N');
$retry = $api->create(1, 'NORMAL', $request, 10, 'AUDITOR', 'Auditor One');
check(!$retry['created'] && $retry['machine_count'] === 2, 'create retry does not duplicate machine rows');
$trains = $api->trains(1, 'NORMAL', '2026-12-04', 10, 'AUDITOR');
check($trains === [['train_no' => '12601', 'token_id' => 'MOBILE-1', 'train_status' => 0]], 'unanswered train has integer completion status 0');
check($api->trains(2, 'NORMAL', '2026-12-04', 10, 'AUDITOR') === [], 'train list is station scoped');
check($api->trains(1, 'NORMAL', '2026-12-04', 11, 'AUDITOR') === [], 'auditor list is owner scoped');
$params = $api->parameters(1, 'NORMAL', $request, 10, 'AUDITOR');
check(count($params['parameters']) === 2 && $params['parameters'][0]['used_status'] === null, 'parameters load precreated rows and retain NULL');
check(array_keys($params['parameters'][0]) === ['machine_id', 'machine_no', 'machine_name', 'used_status'], 'parameter response contains the machine identity and answer');
throwsAs(fn() => $api->parameters(1, 'NORMAL', ['train_no' => 'OTHER', 'token_id' => 'MOBILE-1'], 10, 'AUDITOR'), OutOfBoundsException::class, 'train and token must both match');
throwsAs(fn() => $api->parameters(1, 'NORMAL', $request, 11, 'AUDITOR'), OutOfBoundsException::class, 'another auditor cannot fetch parameters');
throwsAs(fn() => $api->parameters(2, 'NORMAL', $request, 10, 'AUDITOR'), OutOfBoundsException::class, 'another station cannot fetch parameters');
throwsAs(fn() => $api->parameters(1, 'VB', $request, 10, 'AUDITOR'), OutOfBoundsException::class, 'another report type cannot fetch parameters');
throwsAs(fn() => $api->parameters(1, 'NORMAL', ['train_no' => '12601'], 10, 'AUDITOR'), InvalidArgumentException::class, 'token is mandatory for parameters');
throwsAs(fn() => $reports->approve(1, 'NORMAL', 'MOBILE-1'), InvalidArgumentException::class, 'unanswered reports cannot be approved');
check($reports->summary(1, 'NORMAL', '2026-12-04', '2026-12-04')['days'] === [], 'draft reports are excluded from billing summaries');
$partial = $request + ['parameters' => [['machine_id' => 1, 'used_status' => 'Y']]];
check(!$api->update(1, 'NORMAL', $partial, 10, 'AUDITOR')['is_complete'], 'partial parameter update stays incomplete');
check($api->trains(1, 'NORMAL', '2026-12-04', 10, 'AUDITOR')[0]['train_status'] === 0, 'partially answered train stays status 0');
$params = $api->parameters(1, 'NORMAL', $request, 10, 'AUDITOR')['parameters'];
check($params[0]['used_status'] === 'Y' && $params[1]['used_status'] === null, 'partial update changes only the submitted machine');
$api->create(1, 'NORMAL', $request, 10, 'AUDITOR', 'Auditor One');
check($api->parameters(1, 'NORMAL', $request, 10, 'AUDITOR')['parameters'][0]['used_status'] === 'Y', 'create retry never resets saved answers');
$bad = $request + ['parameters' => [['machine_id' => 1, 'used_status' => 'N'], ['machine_id' => 3, 'used_status' => 'N']]];
throwsAs(fn() => $api->update(1, 'NORMAL', $bad, 10, 'AUDITOR'), InvalidArgumentException::class, 'cross-station machine update rejected atomically');
check($api->parameters(1, 'NORMAL', $request, 10, 'AUDITOR')['parameters'][0]['used_status'] === 'Y', 'rejected update does not modify valid rows');
$bad = $request + ['parameters' => [['machine_id' => 1, 'used_status' => null]]];
throwsAs(fn() => $api->update(1, 'NORMAL', $bad, 10, 'AUDITOR'), InvalidArgumentException::class, 'updates require explicit Y or N');
$bad = $request + ['parameters' => [['machine_id' => 1, 'used_status' => 'N'], ['machine_id' => 1, 'used_status' => 'Y']]];
throwsAs(fn() => $api->update(1, 'NORMAL', $bad, 10, 'AUDITOR'), InvalidArgumentException::class, 'duplicate machine updates rejected');
throwsAs(fn() => $api->update(1, 'NORMAL', $partial, 11, 'AUDITOR'), OutOfBoundsException::class, 'another auditor cannot update parameters');
throwsAs(fn() => $api->update(1, 'NORMAL', $partial, 10, 'VIEWER'), RuntimeException::class, 'viewers cannot update');
throwsAs(fn() => $api->create(1, 'NORMAL', $request, 10, 'VIEWER', 'Viewer'), RuntimeException::class, 'viewers cannot create');
$other = $request; $other['token_id'] = 'MOBILE-2'; $other['train_no'] = '12602';
$api->create(1, 'NORMAL', $other, 10, 'AUDITOR', 'Auditor One');
check(count($api->trains(1, 'NORMAL', '2026-12-04', 10, 'AUDITOR')) === 2, 'two trains on the same date remain separate');
$mismatch = $request; $mismatch['train_no'] = '12699';
throwsAs(fn() => $api->create(1, 'NORMAL', $mismatch, 10, 'AUDITOR', 'Auditor One'), DomainException::class, 'same token cannot create a different train');
$finished = $request + ['parameters' => [['machine_id' => 2, 'used_status' => 'N']]];
check($api->update(1, 'NORMAL', $finished, 10, 'AUDITOR')['is_complete'], 'last parameter completes the report');
$listed = array_column($api->trains(1, 'NORMAL', '2026-12-04', 10, 'AUDITOR'), null, 'token_id');
check($listed['MOBILE-1']['train_status'] === 1 && $listed['MOBILE-2']['train_status'] === 0, 'mixed Y/N completes only the answered train');
check($api->parameters(1, 'NORMAL', $other, 10, 'AUDITOR')['parameters'][0]['used_status'] === null, 'updating one train does not change another');
$summary = $reports->summary(1, 'NORMAL', '2026-12-04', '2026-12-04');
check($summary['score'] === 50.0 && $summary['penalty'] === 200.0, 'only complete train reports contribute score and penalty');
$reports->approve(1, 'NORMAL', 'MOBILE-1');
throwsAs(fn() => $api->update(1, 'NORMAL', $partial, 10, 'AUDITOR'), DomainException::class, 'approved parameters cannot be changed');
throwsAs(fn() => $api->create(99, 'NORMAL', $request, 10, 'AUDITOR', 'Auditor One'), InvalidArgumentException::class, 'cannot create a report without station/type machines');
throwsAs(fn() => $api->create(1, 'NORMAL', ['report_date' => '2026-12-04'], 10, 'AUDITOR', 'Auditor One'), InvalidArgumentException::class, 'non-DC reports require a train');

// Execute the actual four endpoint files for every report folder using this local PDO.
function endpoint(string $path, string $method, array $data, string $role = 'AUDITOR', int $station = 1): array {
    $_SESSION = ['user_id' => 10, 'station_id' => $station, 'role' => $role, 'user_name' => 'Test Auditor'];
    $_SERVER['REQUEST_METHOD'] = $method; $_SERVER['CONTENT_TYPE'] = 'application/json';
    $_GET = $method === 'GET' ? $data : []; $_POST = $method === 'POST' ? $data : [];
    http_response_code(200); ob_start();
    require __DIR__ . '/../' . $path;
    $body = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
    return ['code' => http_response_code(), 'body' => $body];
}
$folders = ['normal' => 'NORMAL', 'intensive' => 'INTENSIVE', 'pantrycar' => 'PANTRY', 'prt' => 'PRT', 'vande_bharat' => 'VB', 'depoCleaning' => 'DC'];
foreach ($folders as $folder => $type) {
    if (!$reports->machines(1, $type)) {
        $q = $pdo->prepare('INSERT INTO mcc_machine (station_id, report_type, machine_no, machine_name) VALUES (1, ?, ?, ?)');
        $q->execute([$type, $type . '-1', $type . ' Machine']);
    }
    $prefix = 'api/' . $folder . '/machine/';
    $data = ['token_id' => 'ENDPOINT-' . $type, 'report_date' => '2026-12-06'];
    if ($type !== 'DC') $data['train_no'] = '12601'; else $data['shift_id'] = 2;
    $response = endpoint($prefix . 'create_train.php', 'POST', $data);
    check($response['code'] === 201 && $response['body']['created'], $type . ' create endpoint');
    check(endpoint($prefix . 'create_train.php', 'POST', $data)['code'] === 200, $type . ' create retry');
    $response = endpoint($prefix . 'fetch_trains.php', 'GET', ['date' => '2026-12-06']);
    check($response['body']['trains'] === [['train_no' => $data['train_no'] ?? null, 'token_id' => $data['token_id'], 'train_status' => 0]], $type . ' list endpoint reports unanswered status 0');
    $response = endpoint($prefix . 'fetch_parameters.php', 'POST', $data);
    check($response['code'] === 200 && $response['body']['parameters'][0]['used_status'] === null, $type . ' fetch parameters endpoint');
    $values = array_map(static fn($parameter) => ['machine_id' => $parameter['machine_id'], 'used_status' => 'Y'], $response['body']['parameters']);
    $response = endpoint($prefix . 'update_parameters.php', 'POST', $data + ['parameters' => $values]);
    check($response['code'] === 200 && $response['body']['is_complete'], $type . ' update endpoint');
    $response = endpoint($prefix . 'fetch_trains.php', 'GET', ['date' => '2026-12-06']);
    check($response['body']['trains'][0]['train_status'] === 1, $type . ' list endpoint reports completed status 1');
    check(endpoint($prefix . 'update_parameters.php', 'POST', $data + ['parameters' => $values], 'VIEWER')['code'] === 403, $type . ' endpoint write protection');
}
check(endpoint('api/normal/machine/create_train.php', 'GET', [])['code'] === 405, 'create requires POST');
check(endpoint('api/normal/machine/fetch_parameters.php', 'POST', ['train_no' => 'wrong', 'token_id' => 'MOBILE-1'])['code'] === 404, 'unknown train/token returns 404');
check(endpoint('api/normal/machine/fetch_trains.php', 'GET', ['station_id' => 2])['code'] === 403, 'posted station cannot override the login station');
$_SESSION = []; $_SERVER['REQUEST_METHOD'] = 'GET'; $_GET = []; $_POST = [];
ob_start(); require __DIR__ . '/../api/normal/machine/fetch_trains.php'; ob_end_clean();
check(http_response_code() === 401, 'API requires authenticated session');
session_destroy();
echo 'PASS: ' . $checks . ' machine API workflow checks against MariaDB; isolated database ' . $database . PHP_EOL;
