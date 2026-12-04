<?php
require_once __DIR__ . '/../../_shared/machine_bootstrap.php';

machineApiRun(['POST'], static function (MachineInspection $api, array $data, int $station, int $actor, string $role): array {
    $result = $api->create($station, 'INTENSIVE', $data, $actor, $role, (string)($_SESSION['user_name'] ?? $_SESSION['username'] ?? ''));
    http_response_code($result['created'] ? 201 : 200);
    return ['status' => 'success'] + $result;
});
