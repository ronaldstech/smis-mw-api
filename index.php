<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Http/Response.php';
require_once __DIR__ . '/src/Http/Cors.php';
require_once __DIR__ . '/src/Http/Session.php';
require_once __DIR__ . '/src/Database/Connection.php';
require_once __DIR__ . '/src/Database/ActivityLogger.php';
require_once __DIR__ . '/src/Database/UserRepository.php';
require_once __DIR__ . '/src/Auth/AdminAccess.php';
require_once __DIR__ . '/src/Database/SchoolRepository.php';
require_once __DIR__ . '/src/Database/StaffRepository.php';
require_once __DIR__ . '/src/Database/StudentRepository.php';
require_once __DIR__ . '/src/Database/ClassroomRepository.php';
require_once __DIR__ . '/src/Database/AcademicYearRepository.php';
require_once __DIR__ . '/src/Database/SubjectRepository.php';
require_once __DIR__ . '/src/Database/SubjectTeacherRepository.php';
require_once __DIR__ . '/src/Database/MarkRepository.php';
require_once __DIR__ . '/src/Database/AssessmentRepository.php';
require_once __DIR__ . '/src/Database/GradingKeyRepository.php';
require_once __DIR__ . '/src/Auth/AuthController.php';
require_once __DIR__ . '/src/School/SchoolController.php';
require_once __DIR__ . '/src/Staff/StaffController.php';
require_once __DIR__ . '/src/Student/StudentController.php';
require_once __DIR__ . '/src/ClassroomController.php';
require_once __DIR__ . '/src/AcademicYearController.php';
require_once __DIR__ . '/src/SubjectController.php';
require_once __DIR__ . '/src/SubjectTeacherController.php';
require_once __DIR__ . '/src/MarkController.php';
require_once __DIR__ . '/src/AssessmentController.php';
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
use Smis\Database\SubjectTeacherRepository;
use Smis\Database\MarkRepository;
use Smis\Database\AssessmentRepository;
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
use Smis\Subject\SubjectTeacherController;
use Smis\Subject\MarkController;
use Smis\Settings\AssessmentController;
use Smis\Settings\GradingKeyController;

Cors::sendHeaders();
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

Session::start();

try {
    $pdo = Connection::get();
    $userRepository = new UserRepository($pdo);
    try {
        $userRepository->ensurePhoneColumn();
        $userRepository->ensureRoleValues();
    } catch (\Throwable $e) {
        error_log('SMIS ensureRoleValues skipped: ' . $e->getMessage());
    }

    $auth = new AuthController($userRepository);

    $schoolRepository = new SchoolRepository($pdo);
    try {
        $schoolRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS school ensureTable skipped: ' . $e->getMessage());
    }
    $schools = new SchoolController($schoolRepository);

    $staffRepository = new StaffRepository($pdo);
    try {
        $staffRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS staff ensureTable skipped: ' . $e->getMessage());
    }
    $staff = new StaffController($staffRepository);

    $studentRepository = new StudentRepository($pdo);
    try {
        $studentRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS student ensureTable skipped: ' . $e->getMessage());
    }
    $students = new StudentController($studentRepository);

    $classroomRepository = new ClassroomRepository($pdo);
    try {
        $classroomRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS classroom ensureTable skipped: ' . $e->getMessage());
    }
    $classes = new ClassroomController($classroomRepository);

    $academicYearRepository = new AcademicYearRepository($pdo);
    try {
        $academicYearRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS academic year ensureTable skipped: ' . $e->getMessage());
    }
    $academicYears = new AcademicYearController($academicYearRepository);

    $subjectRepository = new SubjectRepository($pdo);
    try {
        $subjectRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS subject ensureTable skipped: ' . $e->getMessage());
    }
    $subjects = new SubjectController($subjectRepository);

    $subjectTeacherRepository = new SubjectTeacherRepository($pdo);
    try {
        $subjectTeacherRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS subject teacher ensureTable skipped: ' . $e->getMessage());
    }
    $subjectTeachers = new SubjectTeacherController($subjectTeacherRepository);

    $assessmentRepository = new AssessmentRepository($pdo);
    try { $assessmentRepository->ensureTable(); } catch (\Throwable $e) { error_log('SMIS assessment ensureTable skipped: ' . $e->getMessage()); }
    $markRepository = new MarkRepository($pdo);
    try {
        $markRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS mark ensureTable skipped: ' . $e->getMessage());
    }
    $marks = new MarkController($markRepository, $assessmentRepository);
    $assessments = new AssessmentController($assessmentRepository);

    $gradingKeyRepository = new GradingKeyRepository($pdo);
    try {
        $gradingKeyRepository->ensureTable();
    } catch (\Throwable $e) {
        error_log('SMIS grading key ensureTable skipped: ' . $e->getMessage());
    }
    $gradingKeys = new GradingKeyController($gradingKeyRepository);

    $router = new Router();
    $router->post('/', [$auth, 'login']);
    $router->get('/me', [$auth, 'currentUser']);
    $router->get('/login-logs', [$auth, 'loginLogs']);
    $router->post('/profile/update', [$auth, 'updateProfile']);
    $router->post('/profile/password', [$auth, 'changePassword']);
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
    $router->get('/subject-teachers', [$subjectTeachers, 'index']);
    $router->post('/subject-teachers/create', [$subjectTeachers, 'create']);
    $router->post('/subject-teachers/update', [$subjectTeachers, 'update']);
    $router->post('/subject-teachers/delete', [$subjectTeachers, 'delete']);
    $router->get('/marks', [$marks, 'index']);
    $router->post('/marks/save', [$marks, 'save']);
    $router->post('/marks/delete', [$marks, 'delete']);
    $router->get('/assessments', [$assessments, 'index']);
    $router->post('/assessments/create', [$assessments, 'create']);
    $router->post('/assessments/update', [$assessments, 'update']);
    $router->post('/assessments/delete', [$assessments, 'delete']);
    $router->get('/grading-keys', [$gradingKeys, 'index']);
    $router->post('/grading-keys/create', [$gradingKeys, 'create']);
    $router->post('/grading-keys/update', [$gradingKeys, 'update']);
    $router->post('/grading-keys/delete', [$gradingKeys, 'delete']);
    $router->dispatch();

} catch (\Throwable $exception) {
    error_log('SMIS fatal error: ' . $exception->getMessage() . ' in ' . $exception->getFile() . ':' . $exception->getLine());
    Smis\Http\Response::json(500, [
        'error' => $exception->getMessage(),
        'file' => $exception->getFile(),
        'line' => $exception->getLine()
    ]);
}
