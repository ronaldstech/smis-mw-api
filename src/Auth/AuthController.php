<?php
declare(strict_types=1);

namespace Smis\Auth;

use PDO;
use PDOException;
use Smis\Database\UserRepository;
use Smis\Http\Response;

final class AuthController
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function login(): never
    {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        $identifier = is_array($body)
            ? trim((string)($body['identifier'] ?? $body['email'] ?? ''))
            : '';
        $password = is_array($body) ? (string)($body['password'] ?? '') : '';
        $deviceInfo = is_array($body) ? (string)($body['device_info'] ?? 'Unknown Device') : 'Unknown Device';
        $loginTime = is_array($body) ? (string)($body['login_time'] ?? date('Y-m-d H:i:s')) : date('Y-m-d H:i:s');

        if ($identifier === '' || mb_strlen($identifier) > 254 || $password === '' || strlen($password) > 4096) {
            Response::json(422, ['message' => 'Enter your staff number, phone, or email and password.']);
        }

        try {
            $pdo = \Smis\Database\Connection::get();
            $user = $this->users->findActiveByIdentifier($identifier);
        } catch (PDOException $exception) {
            error_log('SMIS user lookup failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'The sign-in service is temporarily unavailable.']);
        }

        if ($user === null || !password_verify($password, $user['password_hash'])) {
            try {
                $pdo = \Smis\Database\Connection::get();
                $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_type VARCHAR(100) NOT NULL,
                    actor_identifier VARCHAR(254) NULL,
                    details TEXT NULL,
                    event_time VARCHAR(64) NOT NULL DEFAULT '',
                    status VARCHAR(32) NOT NULL DEFAULT 'SUCCESS',
                    reason TEXT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

                $stmt = $pdo->prepare("INSERT INTO activity_logs (event_type, actor_identifier, details, event_time, status, reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute(['login_failure', $identifier, $deviceInfo, $loginTime, 'FAILURE', 'Incorrect staff number, phone, email or password']);
            } catch (\Exception $e) {}
            Response::json(401, ['message' => 'Staff number, phone, or email and password are incorrect.']);
        }
        if ($user['role'] === 'school_admin' && $user['school_id'] === null) {
            try {
                $pdo = \Smis\Database\Connection::get();
                $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    event_type VARCHAR(100) NOT NULL,
                    actor_identifier VARCHAR(254) NULL,
                    details TEXT NULL,
                    event_time VARCHAR(64) NOT NULL DEFAULT '',
                    status VARCHAR(32) NOT NULL DEFAULT 'SUCCESS',
                    reason TEXT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

                $stmt = $pdo->prepare("INSERT INTO activity_logs (event_type, actor_identifier, details, event_time, status, reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute(['login_failure', $identifier, $deviceInfo, $loginTime, 'FAILURE', 'School administrator account not assigned to a school']);
            } catch (\Exception $e) {}
            Response::json(403, ['message' => 'This school administrator account is not assigned to a school. Contact a system administrator.']);
        }

        try {
            $pdo = \Smis\Database\Connection::get();
            $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                event_type VARCHAR(100) NOT NULL,
                actor_identifier VARCHAR(254) NULL,
                details TEXT NULL,
                event_time VARCHAR(64) NOT NULL DEFAULT '',
                status VARCHAR(32) NOT NULL DEFAULT 'SUCCESS',
                reason TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");

            $stmt = $pdo->prepare("INSERT INTO activity_logs (event_type, actor_identifier, details, event_time, status, reason) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute(['login_success', $identifier, $deviceInfo, $loginTime, 'SUCCESS', 'Signed in successfully']);
        } catch (\Exception $e) {}

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int)$user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
            'school_id' => $user['school_id'] !== null ? (int)$user['school_id'] : null,
        ];
        Response::json(200, ['message' => 'Signed in successfully.', 'user' => $_SESSION['user']]);
    }

    public function loginLogs(): never
    {
        try {
            $pdo = \Smis\Database\Connection::get();
            $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                event_type VARCHAR(100) NOT NULL,
                actor_identifier VARCHAR(254) NULL,
                details TEXT NULL,
                event_time VARCHAR(64) NOT NULL DEFAULT '',
                status VARCHAR(32) NOT NULL DEFAULT 'SUCCESS',
                reason TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
            \Smis\Database\ActivityLogger::ensureDeviceColumn($pdo);

            $stmt = $pdo->query("SELECT COUNT(*) FROM activity_logs");
            $count = (int)$stmt->fetchColumn();
            if ($count === 0) {
                $seed = $pdo->prepare("INSERT INTO activity_logs (event_type, actor_identifier, details, event_time, status, reason) VALUES (?, ?, ?, ?, ?, ?)");
                $seed->execute(['system_initialized', 'System', 'SMIS-MW System initialized', date('Y-m-d H:i:s'), 'SUCCESS', 'Activity logging system active and ready']);
            }

            $stmt = $pdo->query("SELECT id, event_type, actor_identifier AS identifier, details, device, event_time AS login_time, status, reason, created_at FROM activity_logs ORDER BY id DESC LIMIT 50");
            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            Response::json(200, ['logs' => $logs]);
        } catch (\Throwable $exception) {
            error_log('SMIS activity logs fetch failed: ' . $exception->getMessage());
            Response::json(200, ['logs' => []]);
        }
    }

    public function currentUser(): never
    {
        if (!isset($_SESSION['user'])) Response::json(401, ['message' => 'Please sign in.']);
        $userId = (int)($_SESSION['user']['id'] ?? 0);
        try {
            $user = $this->users->findActiveById($userId);
        } catch (PDOException $exception) {
            error_log('SMIS current user lookup failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'The sign-in service is temporarily unavailable.']);
        }
        if ($user === null) {
            unset($_SESSION['user']);
            Response::json(401, ['message' => 'Your account is inactive. Please sign in again.']);
        }
        if ($user['role'] === 'school_admin' && $user['school_id'] === null) {
            unset($_SESSION['user']);
            Response::json(403, ['message' => 'This school administrator account is not assigned to a school.']);
        }
        $_SESSION['user'] = [
            'id' => (int)$user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
            'school_id' => $user['school_id'] !== null ? (int)$user['school_id'] : null,
        ];
        Response::json(200, ['user' => $_SESSION['user']]);
    }

    public function logout(): never
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }
        session_destroy();
        Response::json(200, ['message' => 'You have signed out.']);
    }
}
