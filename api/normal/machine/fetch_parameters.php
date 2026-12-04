<?php
require_once __DIR__ . '/../../_shared/machine_bootstrap.php';

machineApiRun(['POST'], static function (MachineInspection $api, array $data, int $station, int $actor, string $role): array {
    return ['status' => 'success'] + $api->parameters($station, 'NORMAL', $data, $actor, $role);
});
