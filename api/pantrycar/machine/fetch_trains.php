<?php
require_once __DIR__ . '/../../_shared/machine_bootstrap.php';

machineApiRun(['GET', 'POST'], static function (MachineInspection $api, array $data, int $station, int $actor, string $role): array {
    return ['status' => 'success', 'trains' => $api->trains($station, 'PANTRY', MachineInspection::reportDate($data), $actor, $role)];
});
