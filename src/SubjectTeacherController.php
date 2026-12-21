<?php
declare(strict_types=1);

namespace Smis\Subject;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\SubjectTeacherRepository;
use Smis\Database\ActivityLogger;
use Smis\Http\Response;
use Smis\SchoolMode;

final class SubjectTeacherController
{
    private const CLASS_LEVELS = ['Form 1', 'Form 2', 'Form 3', 'Form 4'];
    private const STATUSES = ['Active', 'Inactive'];

    public function __construct(private readonly SubjectTeacherRepository $assignments)
    {
    }

    public function index(): never
    {
        $context = AdminAccess::staffContext();
        $staffFilter = $context['role'] === 'teacher' ? $context['staff_id'] : null;
        try {
            Response::json(200, ['subject_teachers' => $this->assignments->all($context['school_id'], $staffFilter)]);
        } catch (PDOException $exception) {
            error_log('SMIS subject teachers list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load subject teachers right now.']);
        }
    }

    public function create(): never
    {
        $scope = AdminAccess::schoolScope();
        $mode = SchoolMode::current();
        $data = $this->validate($this->readBody(), $scope, $mode);

        try {
            $assignment = $this->assignments->create($data);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Response::json(409, ['message' => 'This teacher is already assigned to that subject, class, and academic year.']);
            }
            error_log('SMIS subject teacher create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to assign the subject teacher right now.']);
        }

        ActivityLogger::record('subject_teacher_created', $assignment);
        Response::json(201, ['message' => 'Subject teacher assigned successfully.', 'subject_teacher' => $assignment]);
    }

    public function update(): never
    {
        $scope = AdminAccess::schoolScope();
        $mode = SchoolMode::current();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $existing = $this->assignments->findById($id);
        if ($existing === null) {
            Response::json(404, ['message' => 'Subject teacher assignment not found.']);
        }
        AdminAccess::assertSchool($existing['school_id'], $scope);

        $data = $this->validate($body, $scope, $mode);
        try {
            $assignment = $this->assignments->update($id, $data);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Response::json(409, ['message' => 'This teacher is already assigned to that subject, class, and academic year.']);
            }
            error_log('SMIS subject teacher update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the subject teacher assignment right now.']);
        }

        if ($assignment === null) {
            Response::json(404, ['message' => 'Subject teacher assignment not found.']);
        }

        ActivityLogger::record('subject_teacher_updated', $assignment);
        Response::json(200, ['message' => 'Subject teacher assignment updated successfully.', 'subject_teacher' => $assignment]);
    }

    public function delete(): never
    {
        $scope = AdminAccess::schoolScope();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $existing = $this->assignments->findById($id);
        if ($existing === null) {
            Response::json(404, ['message' => 'Subject teacher assignment not found.']);
        }
        AdminAccess::assertSchool($existing['school_id'], $scope);

        try {
            $deleted = $this->assignments->delete($id);
        } catch (PDOException $exception) {
            error_log('SMIS subject teacher delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to remove the subject teacher assignment right now.']);
        }

        if (!$deleted) {
            Response::json(404, ['message' => 'Subject teacher assignment not found.']);
        }

        ActivityLogger::record('subject_teacher_deleted', $existing);
        Response::json(200, ['message' => 'Subject teacher assignment removed successfully.']);
    }

    private function validate(array $body, ?int $scope, string $mode): array
    {
        $schoolId = $scope;
        if ($scope === null) {
            $rawSchool = filter_var($body['school_id'] ?? null, FILTER_VALIDATE_INT);
            if ($rawSchool === false || $rawSchool <= 0) {
                Response::json(422, ['message' => 'Select a school for this assignment.']);
            }
            $schoolId = (int)$rawSchool;
        }
        if (!$this->assignments->schoolExists((int)$schoolId)) {
            Response::json(422, ['message' => 'Select a valid school.']);
        }

        $academicYearId = filter_var($body['academic_year_id'] ?? null, FILTER_VALIDATE_INT);
        if ($academicYearId === false || $academicYearId <= 0 || !$this->assignments->academicYearBelongsToSchool((int)$academicYearId, (int)$schoolId, $mode)) {
            Response::json(422, ['message' => 'Select a valid academic year for the chosen school and mode.']);
        }

        $subjectId = filter_var($body['subject_id'] ?? null, FILTER_VALIDATE_INT);
        if ($subjectId === false || $subjectId <= 0 || !$this->assignments->subjectExistsInMode((int)$subjectId, $mode)) {
            Response::json(422, ['message' => 'Select a valid subject.']);
        }

        $staffId = filter_var($body['staff_id'] ?? null, FILTER_VALIDATE_INT);
        if ($staffId === false || $staffId <= 0 || !$this->assignments->staffBelongsToSchool((int)$staffId, (int)$schoolId)) {
            Response::json(422, ['message' => 'Select a valid staff member belonging to the chosen school.']);
        }

        $classLevel = trim((string)($body['class_level'] ?? ''));
        if (!in_array($classLevel, self::CLASS_LEVELS, true)) {
            Response::json(422, ['message' => 'Select Form 1, Form 2, Form 3, or Form 4.']);
        }

        $status = trim((string)($body['status'] ?? 'Active'));
        if (!in_array($status, self::STATUSES, true)) {
            Response::json(422, ['message' => 'Select Active or Inactive as the assignment status.']);
        }

        return [
            'school_id' => (int)$schoolId,
            'school_mode' => $mode,
            'academic_year_id' => (int)$academicYearId,
            'subject_id' => (int)$subjectId,
            'staff_id' => (int)$staffId,
            'class_level' => $classLevel,
            'status' => $status,
        ];
    }

    private function readBody(): array
    {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) {
            Response::json(400, ['message' => 'Invalid JSON request body.']);
        }
        return $body;
    }

    private function validateId(mixed $raw): int
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) {
            Response::json(422, ['message' => 'A valid assignment ID is required.']);
        }
        return (int)$id;
    }
}
