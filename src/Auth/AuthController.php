<?php
declare(strict_types=1);

namespace Smis\Auth;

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
        $email = is_array($body) ? strtolower(trim((string)($body['email'] ?? ''))) : '';
        $password = is_array($body) ? (string)($body['password'] ?? '') : '';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '' || strlen($password) > 4096) {
            Response::json(422, ['message' => 'Enter a valid email address and password.']);
        }

        try {
            $user = $this->users->findActiveByEmail($email);
        } catch (PDOException $exception) {
            error_log('SMIS user lookup failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'The sign-in service is temporarily unavailable.']);
        }

        if ($user === null || !password_verify($password, $user['password_hash'])) {
            Response::json(401, ['message' => 'Email or password is incorrect.']);
        }

        session_regenerate_id(true);
        $_SESSION['user'] = [
            'id' => (int)$user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role'],
        ];
        Response::json(200, ['message' => 'Signed in successfully.', 'user' => $_SESSION['user']]);
    }

    public function currentUser(): never
    {
        if (!isset($_SESSION['user'])) Response::json(401, ['message' => 'Please sign in.']);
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
