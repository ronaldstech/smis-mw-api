<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Http/Response.php';
require_once __DIR__ . '/src/Http/Cors.php';
require_once __DIR__ . '/src/Http/Session.php';
require_once __DIR__ . '/src/Database/Connection.php';
require_once __DIR__ . '/src/Database/UserRepository.php';
require_once __DIR__ . '/src/Database/SchoolRepository.php';
require_once __DIR__ . '/src/Database/StaffRepository.php';
require_once __DIR__ . '/src/Auth/AuthController.php';
require_once __DIR__ . '/src/School/SchoolController.php';
require_once __DIR__ . '/src/Staff/StaffController.php';
require_once __DIR__ . '/src/Router.php';

use Smis\Auth\AuthController;
use Smis\Database\Connection;
use Smis\Database\SchoolRepository;
use Smis\Database\StaffRepository;
use Smis\Database\UserRepository;
use Smis\Http\Cors;
use Smis\Http\Session;
use Smis\Router;
use Smis\School\SchoolController;
use Smis\Staff\StaffController;

Cors::sendHeaders();
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

Session::start();

$router = new Router();
try {
    $pdo = Connection::get();
    $auth = new AuthController(new UserRepository($pdo));
    $schools = new SchoolController(new SchoolRepository($pdo));
    $staffRepository = new StaffRepository($pdo);
    $staffRepository->ensureTable();
    $staff = new StaffController($staffRepository);
} catch (\PDOException $exception) {
    error_log('SMIS database connection failed: ' . $exception->getMessage());
    Smis\Http\Response::json(500, ['message' => 'The sign-in service is temporarily unavailable.']);
}
$router->post('/', [$auth, 'login']);
$router->get('/me', [$auth, 'currentUser']);
$router->post('/logout', [$auth, 'logout']);
$router->get('/schools', [$schools, 'index']);
$router->post('/schools/create', [$schools, 'create']);
$router->post('/schools/update', [$schools, 'update']);
$router->post('/schools/delete', [$schools, 'delete']);
$router->get('/staff', [$staff, 'index']);
$router->post('/staff/create', [$staff, 'create']);
$router->post('/staff/update', [$staff, 'update']);
$router->post('/staff/delete', [$staff, 'delete']);
$router->dispatch();
