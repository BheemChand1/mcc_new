<?php
require_once __DIR__ . '/../../_shared/machine_bootstrap.php';

machineApiRun(['POST'], static function (MachineInspection $api, array $data, int $station, int $actor, string $role): array {
    global $pdo;
    $stmt = $pdo->prepare(
        'SELECT id AS machine_id, machine_no, machine_name
         FROM mcc_machine
         WHERE station_id = ? AND report_type = ?
         ORDER BY id ASC'
    );
    $stmt->execute([$station, 'DC']);

    $parameters = array_map(static function (array $row): array {
        return [
            'machine_id' => (int)$row['machine_id'],
            'machine_no' => $row['machine_no'],
            'machine_name' => $row['machine_name'],
            'used_status' => null,
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));

    return [
        'status' => 'success',
        'station_id' => $station,
        'parameters' => $parameters,
    ];
});
