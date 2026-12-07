<?php
date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../../_shared/machine_bootstrap.php';

machineApiRun(['POST'], static function (MachineInspection $api, array $data, int $station, int $actor, string $role): array {
    if (!in_array($role, ['AUDITOR', 'EDITOR', 'CDO'], true)) {
        throw new RuntimeException('This account cannot submit machine reports.');
    }

    $values = $data['values'] ?? null;
    if (!is_array($values) || !$values) {
        throw new InvalidArgumentException('values must be a nonempty array.');
    }

    $reportDate = trim((string)($data['report_date'] ?? ''));
    if ($reportDate === '') {
        $reportDate = date('Y-m-d');
    } else {
        $parsed = DateTime::createFromFormat('d-m-Y', $reportDate);
        if (!$parsed || $parsed->format('d-m-Y') !== $reportDate) {
            $parsed = DateTime::createFromFormat('Y-m-d', $reportDate);
        }
        if (!$parsed) {
            throw new InvalidArgumentException('report_date must use DD-MM-YYYY or YYYY-MM-DD format.');
        }
        $reportDate = $parsed->format('Y-m-d');
    }

    $normalised = [];
    foreach ($values as $value) {
        if (!is_array($value)) {
            throw new InvalidArgumentException('Each value must be an object.');
        }
        $machineId = filter_var($value['machine_id'] ?? null, FILTER_VALIDATE_INT);
        $status = strtoupper(trim((string)($value['value'] ?? '')));
        if (!$machineId || !in_array($status, ['Y', 'N'], true) || isset($normalised[$machineId])) {
            throw new InvalidArgumentException('Each value needs a unique machine_id and value Y or N.');
        }
        $normalised[$machineId] = $status;
    }

    global $pdo;
    $pdo->beginTransaction();
    try {
        $machineStmt = $pdo->prepare(
            'SELECT id FROM mcc_machine
             WHERE station_id = ? AND report_type = ?
             ORDER BY id ASC'
        );
        $machineStmt->execute([$station, 'DC']);
        $machineIds = array_map('intval', $machineStmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$machineIds) {
            throw new InvalidArgumentException('No Depot Cleaning machines are configured for this station.');
        }
        foreach (array_keys($normalised) as $machineId) {
            if (!in_array((int)$machineId, $machineIds, true)) {
                throw new InvalidArgumentException('Machine does not belong to this station.');
            }
        }

        $token = 'DC-' . $station . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));
        $auditorName = trim((string)($data['auditor_name'] ?? ($_SESSION['user_name'] ?? $_SESSION['username'] ?? '')));
        $insert = $pdo->prepare(
            'INSERT INTO mcc_machine_report
             (station_id, report_type, token_id, train_no, machine_id, used_status, shift_id, report_date, audit_by, auditor_name)
             VALUES (?, ?, ?, NULL, ?, ?, NULL, ?, ?, ?)'
        );
        foreach ($normalised as $machineId => $status) {
            $insert->execute([$station, 'DC', $token, $machineId, $status, $reportDate, $actor, $auditorName]);
        }
        $pdo->commit();

        return [
            'status' => 'success',
            'station_id' => $station,
            'token_id' => $token,
            'report_date' => $reportDate,
            'parameters_saved' => count($normalised),
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
});
