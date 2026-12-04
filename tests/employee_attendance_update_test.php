<?php
require_once __DIR__ . '/../includes/EmployeeUpdates.php';
$dsn = getenv('MCC_MACHINE_TEST_DSN');
if ($dsn !== 'mysql:host=127.0.0.1;port=33316;charset=utf8mb4') {
    fwrite(STDERR, 'Use the disposable localhost MariaDB on port 33316.' . PHP_EOL); exit(1);
}
$pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$database = 'mcc_employee_test_' . bin2hex(random_bytes(6));
$pdo->exec("CREATE DATABASE `$database`");
$pdo->exec("USE `$database`");
$pdo->exec('CREATE TABLE mcc_stations (station_id INT PRIMARY KEY, station_name VARCHAR(100)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE mcc_employee (id INT PRIMARY KEY, station_id INT, employee_id VARCHAR(100), full_name VARCHAR(100)) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE attendance_logs (id INT PRIMARY KEY, employee_code VARCHAR(100), punch_time DATETIME) ENGINE=InnoDB');
$pdo->exec("INSERT INTO mcc_stations VALUES (1, 'Mysore'), (2, 'Other Station')");
$pdo->exec("INSERT INTO mcc_employee VALUES (1,1,'OLD','Employee One'),(2,2,'OTHER','Employee Two'),(3,1,'NOLOG','Employee Three')");
$pdo->exec("INSERT INTO attendance_logs VALUES (1,'OLD','2026-01-01 06:00:00'),(2,'OLD','2026-12-04 06:00:00'),(3,'OTHER','2026-12-04 06:00:00'),(4,'UNRELATED','2026-12-04 06:00:00')");
$checks = 0;
function employeeCheck(bool $condition, string $message): void {
    global $checks;
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    $checks++;
}
function employeeEdit(PDO $pdo, int $station, int $id, string $code): void {
    updateEmployeeDetails($pdo, $station, $id, ['employee_id = :employee_id', 'full_name = :full_name'], ['employee_id' => $code, 'full_name' => 'Updated Name', 'id' => $id]);
}
employeeEdit($pdo, 1, 1, 'NEW');
employeeCheck($pdo->query('SELECT employee_id FROM mcc_employee WHERE id=1')->fetchColumn() === 'NEW', 'employee ID saved');
employeeCheck((int)$pdo->query("SELECT COUNT(*) FROM attendance_logs WHERE employee_code='NEW'")->fetchColumn() === 2, 'all old Mysore punches renamed');
employeeCheck($pdo->query('SELECT punch_time FROM attendance_logs WHERE id=1')->fetchColumn() === '2026-01-01 06:00:00', 'historical punch times unchanged');
employeeCheck($pdo->query('SELECT employee_code FROM attendance_logs WHERE id=4')->fetchColumn() === 'UNRELATED', 'unrelated codes untouched');
employeeEdit($pdo, 2, 2, 'OTHER-NEW');
employeeCheck($pdo->query('SELECT employee_code FROM attendance_logs WHERE id=3')->fetchColumn() === 'OTHER', 'other station attendance untouched');
employeeEdit($pdo, 1, 3, 'NOLOG-NEW');
employeeCheck($pdo->query('SELECT employee_id FROM mcc_employee WHERE id=3')->fetchColumn() === 'NOLOG-NEW', 'rename works without attendance');
try { employeeEdit($pdo, 2, 1, 'WRONG'); throw new LogicException('Expected station rejection'); }
catch (RuntimeException $e) { employeeCheck($pdo->query('SELECT employee_id FROM mcc_employee WHERE id=1')->fetchColumn() === 'NEW', 'cannot change another station employee'); }
$pdo->exec("CREATE TRIGGER reject_attendance_rename BEFORE UPDATE ON attendance_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Simulated attendance failure'");
try { employeeEdit($pdo, 1, 1, 'FAIL'); throw new LogicException('Expected attendance failure'); }
catch (PDOException $e) {
    employeeCheck($pdo->query('SELECT employee_id FROM mcc_employee WHERE id=1')->fetchColumn() === 'NEW', 'attendance failure rolls employee ID back');
    employeeCheck($pdo->query('SELECT employee_code FROM attendance_logs WHERE id=1')->fetchColumn() === 'NEW', 'attendance failure keeps old punches');
}
// Unchanged IDs must not issue an attendance update (the trigger would reject it).
employeeEdit($pdo, 1, 1, 'NEW');
employeeCheck($pdo->query('SELECT full_name FROM mcc_employee WHERE id=1')->fetchColumn() === 'Updated Name', 'normal edits do not rewrite attendance');
$pdo->exec("INSERT INTO mcc_employee VALUES (4,2,'NEW','Historical Duplicate')");
try { employeeEdit($pdo, 1, 1, 'AMBIGUOUS'); throw new LogicException('Expected ambiguous code rejection'); }
catch (RuntimeException $e) { employeeCheck($pdo->query('SELECT employee_id FROM mcc_employee WHERE id=1')->fetchColumn() === 'NEW', 'duplicate old code cannot relabel another employee attendance'); }
employeeCheck(!$pdo->inTransaction(), 'transactions closed after saves and failures');
echo 'PASS: ' . $checks . ' employee attendance update checks; isolated database ' . $database . PHP_EOL;
