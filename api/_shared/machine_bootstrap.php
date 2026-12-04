<?php
require_once __DIR__ . '/MachineInspection.php';

/** Shared request parsing/authentication, without dispatching hidden API actions. */
function machineApiRun(array $methods, callable $handler): void
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, $methods, true)) {
            header('Allow: ' . implode(', ', $methods));
            http_response_code(405);
            echo json_encode(['status' => 'error', 'message' => 'Unsupported request method.']);
            return;
        }
        if (session_status() === PHP_SESSION_NONE) session_start();
        if (empty($_SESSION['user_id']) || empty($_SESSION['station_id'])) {
            http_response_code(401);
            echo json_encode(['status' => 'error', 'message' => 'Log in and retain the session cookie.']);
            return;
        }
        $role = strtoupper($_SESSION['role'] ?? '');
        if (!in_array($role, ['AUDITOR', 'EDITOR', 'CDO', 'VIEWER'], true)) throw new RuntimeException('This account cannot access machine reports.');
        $raw = file_get_contents('php://input');
        $body = [];
        if ($method === 'POST') {
            if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) throw new InvalidArgumentException('Send POST requests as application/json.');
            if ($raw !== '') {
                $body = json_decode($raw, true);
                if (!is_array($body) || json_last_error() !== JSON_ERROR_NONE) throw new InvalidArgumentException('Invalid JSON request body.');
            }
        }
        $data = array_replace($_GET, $_POST, $body);
        $station = (int)$_SESSION['station_id']; $actor = (int)$_SESSION['user_id'];
        if (isset($data['station_id']) && (int)$data['station_id'] !== $station) throw new RuntimeException('Station does not match your account.');
        global $pdo;
        if (!isset($pdo)) require __DIR__ . '/../../connection.php';
        $result = $handler(new MachineInspection($pdo), $data, $station, $actor, $role);
        echo json_encode($result);
    } catch (InvalidArgumentException $e) {
        http_response_code(400); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    } catch (OutOfBoundsException $e) {
        http_response_code(404); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    } catch (DomainException $e) {
        http_response_code(409); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    } catch (PDOException $e) {
        error_log('Machine API: ' . $e->getMessage());
        http_response_code(500); echo json_encode(['status' => 'error', 'message' => 'Could not load or save machine data.']);
    } catch (RuntimeException $e) {
        http_response_code(403); echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
}
