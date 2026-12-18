<?php
declare(strict_types=1);

namespace Smis\Classroom;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\ClassroomRepository;
use Smis\Http\Response;
use Smis\SchoolMode;

final class ClassroomController
{
    private const STATUSES = ['Active', 'Inactive'];

    public function __construct(private readonly ClassroomRepository $classes)
    {
    }

    public function index(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        try {
            $records = $this->classes->all($schoolScope);
        } catch (PDOException $exception) {
            error_log('SMIS classes list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load classes right now.']);
        }
        Response::json(200, ['classes' => $records]);
    }

    public function create(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $data = $this->validatePayload($this->readJsonBody());
        $data['school_mode'] = SchoolMode::current();
        AdminAccess::assertSchool($data['school_id'], $schoolScope);
        try {
            $class = $this->classes->create($data);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Response::json(409, ['message' => 'That class, section, school, and academic year combination already exists.']);
            }
            error_log('SMIS class create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to create the class right now.']);
        } catch (\InvalidArgumentException $exception) {
            Response::json(422, ['message' => $exception->getMessage()]);
        }
        Response::json(201, ['message' => 'Class created successfully.', 'class' => $class]);
    }

    public function update(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);
        $data = $this->validatePayload($body);
        $data['school_mode'] = SchoolMode::current();
        $current = $this->classes->findById($id);
        if ($current === null) Response::json(404, ['message' => 'Class not found.']);
        try {
            if ($schoolScope !== null) {
                $existing = $this->classes->findById($id);
                if ($existing === null) Response::json(404, ['message' => 'Class not found.']);
                AdminAccess::assertSchool($existing['school_id'], $schoolScope);
                AdminAccess::assertSchool($data['school_id'], $schoolScope);
            }
            $class = $this->classes->update($id, $data);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Response::json(409, ['message' => 'That class, section, school, and academic year combination already exists.']);
            }
            error_log('SMIS class update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the class right now.']);
        } catch (\InvalidArgumentException $exception) {
            Response::json(422, ['message' => $exception->getMessage()]);
        }
        if ($class === null) Response::json(404, ['message' => 'Class not found.']);
        Response::json(200, ['message' => 'Class updated successfully.', 'class' => $class]);
    }

    public function delete(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);
        try {
            $current = $this->classes->findById($id);
            if ($current === null) Response::json(404, ['message' => 'Class not found.']);
            if ($schoolScope !== null) {
                $existing = $this->classes->findById($id);
                if ($existing === null) Response::json(404, ['message' => 'Class not found.']);
                AdminAccess::assertSchool($existing['school_id'], $schoolScope);
            }
            $deleted = $this->classes->delete($id);
        } catch (PDOException $exception) {
            error_log('SMIS class delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the class right now.']);
        }
        if (!$deleted) Response::json(404, ['message' => 'Class not found.']);
        Response::json(200, ['message' => 'Class deleted successfully.']);
    }

    private function readJsonBody(): array
    {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) Response::json(400, ['message' => 'Invalid JSON request body.']);
        return $body;
    }

    private function validateId(mixed $rawId): int
    {
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) Response::json(422, ['message' => 'A valid class ID is required.']);
        return (int)$id;
    }

    private function validatePayload(array $body): array
    {
        $className = trim((string)($body['class_name'] ?? ''));
        $section = trim((string)($body['section'] ?? ''));
        $academicYear = filter_var($body['academic_year'] ?? null, FILTER_VALIDATE_INT);
        $schoolId = filter_var($body['school_id'] ?? null, FILTER_VALIDATE_INT);
        $rawTeacherId = $body['teacher_id'] ?? null;
        $teacherId = null;
        if ($rawTeacherId !== null && $rawTeacherId !== '') {
            $teacherId = filter_var($rawTeacherId, FILTER_VALIDATE_INT);
            if ($teacherId === false || $teacherId <= 0) Response::json(422, ['message' => 'Select a valid class teacher.']);
        }
        $capacity = filter_var($body['capacity'] ?? null, FILTER_VALIDATE_INT);
        $status = trim((string)($body['status'] ?? 'Active'));

        if ($className === '' || mb_strlen($className) > 80) {
            Response::json(422, ['message' => 'Class name is required and must be 80 characters or fewer.']);
        }
        if (mb_strlen($section) > 20) Response::json(422, ['message' => 'Section must be 20 characters or fewer.']);
        if ($academicYear === false || $academicYear < 2000 || $academicYear > 2100) {
            Response::json(422, ['message' => 'Enter a valid academic year between 2000 and 2100.']);
        }
        if ($schoolId === false || $schoolId <= 0) Response::json(422, ['message' => 'Select a valid school.']);
        if ($capacity === false || $capacity < 1 || $capacity > 500) {
            Response::json(422, ['message' => 'Class capacity must be between 1 and 500.']);
        }
        if (!in_array($status, self::STATUSES, true)) Response::json(422, ['message' => 'Select a valid class status.']);

        return [
            'class_name' => $className,
            'section' => $section,
            'academic_year' => (int)$academicYear,
            'school_id' => (int)$schoolId,
            'teacher_id' => $teacherId === null ? null : (int)$teacherId,
            'capacity' => (int)$capacity,
            'status' => $status,
        ];
    }
}
