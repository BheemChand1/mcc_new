<?php

/** Save employee edits and keep Mysore biometric attendance linked to the new ID. */
function updateEmployeeDetails(PDO $pdo, int $stationId, int $id, array $updateFields, array $params): void
{
    $pdo->beginTransaction();
    try {
        // Read the current persisted ID, not an old value supplied by the browser.
        $current = $pdo->prepare('SELECT e.employee_id, s.station_name FROM mcc_employee e JOIN mcc_stations s ON s.station_id = e.station_id WHERE e.id = ? AND e.station_id = ? FOR UPDATE');
        $current->execute([$id, $stationId]);
        $employee = $current->fetch(PDO::FETCH_ASSOC);
        if (!$employee) throw new RuntimeException('Employee not found for your station.');

        $oldCode = (string)$employee['employee_id'];
        $newCode = (string)$params['employee_id'];
        $syncAttendance = strcasecmp(trim((string)$employee['station_name']), 'Mysore') === 0 && $oldCode !== $newCode;
        if ($syncAttendance) {
            // Attendance has no station key: do not relabel another employee's punches
            // if historical master data contains a duplicate employee code.
            $duplicate = $pdo->prepare('SELECT id FROM mcc_employee WHERE employee_id = ? AND id <> ? LIMIT 1 FOR UPDATE');
            $duplicate->execute([$oldCode, $id]);
            if ($duplicate->fetchColumn() !== false) throw new RuntimeException('The old employee ID is shared by another employee. Resolve the duplicate before changing it.');
        }

        $params['id'] = $id;
        $params['employee_station_id'] = $stationId;
        $stmt = $pdo->prepare('UPDATE mcc_employee SET ' . implode(', ', $updateFields) . ' WHERE id = :id AND station_id = :employee_station_id');
        $stmt->execute($params);

        if ($syncAttendance) {
            $attendance = $pdo->prepare('UPDATE attendance_logs SET employee_code = ? WHERE employee_code = ?');
            $attendance->execute([$newCode, $oldCode]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
