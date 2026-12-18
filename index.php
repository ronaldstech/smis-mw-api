<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Http/Response.php';
require_once __DIR__ . '/src/Http/Cors.php';
require_once __DIR__ . '/src/Http/Session.php';
require_once __DIR__ . '/src/Database/Connection.php';
require_once __DIR__ . '/src/Database/UserRepository.php';
require_once __DIR__ . '/src/Auth/AdminAccess.php';
require_once __DIR__ . '/src/Database/SchoolRepository.php';
require_once __DIR__ . '/src/Database/StaffRepository.php';
require_once __DIR__ . '/src/Database/StudentRepository.php';
require_once __DIR__ . '/src/Database/ClassroomRepository.php';
require_once __DIR__ . '/src/Database/AcademicYearRepository.php';
require_once __DIR__ . '/src/Database/SubjectRepository.php';
require_once __DIR__ . '/src/Database/GradingKeyRepository.php';
require_once __DIR__ . '/src/Auth/AuthController.php';
require_once __DIR__ . '/src/School/SchoolController.php';
require_once __DIR__ . '/src/Staff/StaffController.php';
require_once __DIR__ . '/src/Student/StudentController.php';
require_once __DIR__ . '/src/ClassroomController.php';
require_once __DIR__ . '/src/AcademicYearController.php';
require_once __DIR__ . '/src/SubjectController.php';
require_once __DIR__ . '/src/GradingKeyController.php';
require_once __DIR__ . '/src/Router.php';
require_once __DIR__ . '/src/SchoolMode.php';

use Smis\Auth\AuthController;
use Smis\Database\Connection;
use Smis\Database\SchoolRepository;
use Smis\Database\StaffRepository;
use Smis\Database\StudentRepository;
use Smis\Database\ClassroomRepository;
use Smis\Database\AcademicYearRepository;
use Smis\Database\SubjectRepository;
use Smis\Database\GradingKeyRepository;
use Smis\Database\UserRepository;
use Smis\Http\Cors;
use Smis\Http\Session;
use Smis\Router;
use Smis\School\SchoolController;
use Smis\Staff\StaffController;
use Smis\Student\StudentController;
use Smis\Classroom\ClassroomController;
use Smis\Settings\AcademicYearController;
use Smis\Subject\SubjectController;
use Smis\Settings\GradingKeyController;

Cors::sendHeaders();
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['action'] ?? null) === 'health') {
    try {
        Connection::get()->query('SELECT 1');
        Smis\Http\Response::json(200, ['status' => 'ok', 'database' => 'connected']);
    } catch (\PDOException $exception) {
        error_log('SMIS health check database connection failed: ' . $exception->getMessage());
        Smis\Http\Response::json(503, ['status' => 'error', 'database' => 'unavailable']);
    }
}

Session::start();

$router = new Router();
try {
    $pdo = Connection::get();
    $userRepository = new UserRepository($pdo);
    $userRepository->ensureRoleValues();
    $auth = new AuthController($userRepository);
    $schoolRepository = new SchoolRepository($pdo);
    $schoolRepository->ensureTable();
    $schools = new SchoolController($schoolRepository);
    $staffRepository = new StaffRepository($pdo);
    $staffRepository->ensureTable();
    $staff = new StaffController($staffRepository);
    $studentRepository = new StudentRepository($pdo);
    $studentRepository->ensureTable();
    $students = new StudentController($studentRepository);
    $classroomRepository = new ClassroomRepository($pdo);
    $classroomRepository->ensureTable();
    $classes = new ClassroomController($classroomRepository);
    $academicYearRepository = new AcademicYearRepository($pdo);
    $academicYearRepository->ensureTable();
    $academicYears = new AcademicYearController($academicYearRepository);
    $subjectRepository = new SubjectRepository($pdo);
    $subjectRepository->ensureTable();
    $subjects = new SubjectController($subjectRepository);
    $gradingKeyRepository = new GradingKeyRepository($pdo);
    $gradingKeyRepository->ensureTable();
    $gradingKeys = new GradingKeyController($gradingKeyRepository);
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
$router->get('/students', [$students, 'index']);
$router->post('/students/create', [$students, 'create']);
$router->post('/students/update', [$students, 'update']);
$router->post('/students/delete', [$students, 'delete']);
$router->get('/classes', [$classes, 'index']);
$router->post('/classes/create', [$classes, 'create']);
$router->post('/classes/update', [$classes, 'update']);
$router->post('/classes/delete', [$classes, 'delete']);
$router->get('/academic-years', [$academicYears, 'index']);
$router->post('/academic-years/create', [$academicYears, 'create']);
$router->post('/academic-years/update', [$academicYears, 'update']);
$router->post('/academic-years/delete', [$academicYears, 'delete']);
$router->get('/subjects', [$subjects, 'index']);
$router->post('/subjects/create', [$subjects, 'create']);
$router->post('/subjects/update', [$subjects, 'update']);
$router->post('/subjects/delete', [$subjects, 'delete']);
$router->get('/grading-keys', [$gradingKeys, 'index']);
$router->post('/grading-keys/create', [$gradingKeys, 'create']);
$router->post('/grading-keys/update', [$gradingKeys, 'update']);
$router->post('/grading-keys/delete', [$gradingKeys, 'delete']);
$router->dispatch();
