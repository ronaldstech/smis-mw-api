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

        if ($identifier === '' || mb_strlen($identifier) > 254 || $password === '' || strlen($password) > 4096) {
            $this->logLoginActivity('login_failure', $identifier, 'FAILURE', 'Invalid login request.');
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
            $this->logLoginActivity('login_failure', $identifier, 'FAILURE', 'Incorrect staff number, phone, email or password.');
            Response::json(401, ['message' => 'Staff number, phone, or email and password are incorrect.']);
        }
        if ($user['role'] === 'school_admin' && $user['school_id'] === null) {
            $this->logLoginActivity('login_failure', $identifier, 'FAILURE', 'School administrator account not assigned to a school.', $user);
            Response::json(403, ['message' => 'This school administrator account is not assigned to a school. Contact a system administrator.']);
        }

        $this->logLoginActivity('login_success', $identifier, 'SUCCESS', 'Signed in successfully.', $user);

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int)$user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
            'staff_number' => $user['staff_number'] ?? null,
            'phone' => $user['phone'] ?? null,
            'school_id' => $user['school_id'] !== null ? (int)$user['school_id'] : null,
        ];
        Response::json(200, ['message' => 'Signed in successfully.', 'user' => $_SESSION['user']]);
    }

    public function updateProfile(): never
    {
        if (!isset($_SESSION['user'])) Response::json(401, ['message' => 'Please sign in.']);
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        $name = is_array($body) ? trim((string)($body['name'] ?? '')) : '';
        $email = is_array($body) ? strtolower(trim((string)($body['email'] ?? ''))) : '';
        $phone = is_array($body) ? trim((string)($body['phone'] ?? '')) : '';
        if (mb_strlen($name) < 2 || mb_strlen($name) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254 || strlen($phone) > 40 || !preg_match('/^\+?[0-9][0-9\s().-]{6,38}$/', $phone)) {
            Response::json(422, ['message' => 'Enter a valid name, email address, and phone number.']);
        }
        try {
            $userId = (int)$_SESSION['user']['id'];
            $this->users->updateProfile($userId, $name, $email, $phone);
            $_SESSION['user']['name'] = $name;
            $_SESSION['user']['email'] = $email;
            $_SESSION['user']['phone'] = $phone;
            \Smis\Database\ActivityLogger::record('profile_updated', ['name' => $name, 'email' => $email]);
            Response::json(200, ['user' => $_SESSION['user']]);
        } catch (\PDOException $exception) {
            if ((string)$exception->getCode() === '23000') Response::json(409, ['message' => 'That email address is already in use.']);
            error_log('SMIS profile update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update your profile right now.']);
        }
    }

    public function changePassword(): never
    {
        if (!isset($_SESSION['user'])) Response::json(401, ['message' => 'Please sign in.']);
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        $currentPassword = is_array($body) ? (string)($body['current_password'] ?? '') : '';
        $newPassword = is_array($body) ? (string)($body['new_password'] ?? '') : '';
        if ($currentPassword === '' || strlen($currentPassword) > 4096 || strlen($newPassword) < 12 || strlen($newPassword) > 4096) {
            Response::json(422, ['message' => 'Enter your current password and a new password with at least 12 characters.']);
        }
        try {
            $userId = (int)$_SESSION['user']['id'];
            $user = $this->users->findActiveById($userId);
            if ($user === null) Response::json(401, ['message' => 'Your account is no longer active.']);
            if (!password_verify($currentPassword, (string)$user['password_hash'])) Response::json(403, ['message' => 'Your current password is incorrect.']);
            if (password_verify($newPassword, (string)$user['password_hash'])) Response::json(422, ['message' => 'Choose a password different from your current password.']);
            $this->users->updatePassword($userId, password_hash($newPassword, PASSWORD_DEFAULT));
            \Smis\Database\ActivityLogger::record('password_changed', ['email' => $_SESSION['user']['email'] ?? null]);
            session_regenerate_id(true);
            Response::json(200, ['message' => 'Password changed successfully.']);
        } catch (\Throwable $exception) {
            error_log('SMIS password update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to change your password right now.']);
        }
    }
    public function loginLogs(): never
    {
        $role = strtolower(trim((string)($_SESSION['user']['role'] ?? '')));
        if (!in_array($role, ['admin', 'system_admin'], true)) {
            Response::json(403, ['message' => 'Only system administrators can view activity logs.']);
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
            \Smis\Database\ActivityLogger::ensureActivityColumns($pdo);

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
            'staff_number' => $user['staff_number'] ?? null,
            'phone' => $user['phone'] ?? null,
            'school_id' => $user['school_id'] !== null ? (int)$user['school_id'] : null,
        ];
        Response::json(200, ['user' => $_SESSION['user']]);
    }

    private function logLoginActivity(string $eventType, string $identifier, string $status, string $reason, ?array $user = null): void
    {
        try {
            $pdo = \Smis\Database\Connection::get();
            $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                event_type VARCHAR(100) NOT NULL,
                actor_identifier VARCHAR(254) NULL,
                details TEXT NULL,
                device VARCHAR(255) NULL,
                event_time VARCHAR(64) NOT NULL DEFAULT '',
                status VARCHAR(32) NOT NULL DEFAULT 'SUCCESS',
                reason TEXT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;");
            \Smis\Database\ActivityLogger::ensureActivityColumns($pdo);

            $userAgent = (string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown device');
            $details = json_encode([
                'action' => $eventType,
                'actor_name' => $user['name'] ?? null,
                'actor_role' => $user['role'] ?? null,
                'device_info' => substr($userAgent, 0, 1000),
                'ip_address' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $statement = $pdo->prepare(
                'INSERT INTO activity_logs (event_type, actor_identifier, details, device, event_time, status, reason) VALUES (:event_type, :actor, :details, :device, :event_time, :status, :reason)'
            );
            $statement->execute([
                'event_type' => $eventType,
                'actor' => $identifier !== '' ? substr($identifier, 0, 254) : null,
                'details' => $details ?: '{}',
                'device' => \Smis\Database\ActivityLogger::deviceLabel($userAgent),
                'event_time' => date('Y-m-d H:i:s'),
                'status' => $status,
                'reason' => $reason,
            ]);
        } catch (\Throwable $exception) {
            error_log('SMIS login activity log write failed: ' . $exception->getMessage());
        }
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
