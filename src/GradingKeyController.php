<?php
declare(strict_types=1);

namespace Smis\Settings;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\GradingKeyRepository;
use Smis\Database\ActivityLogger;
use Smis\Http\Response;
use Smis\SchoolMode;

final class GradingKeyController
{
    public function __construct(private readonly GradingKeyRepository $gradingKeys)
    {
    }

    public function index(): never
    {
        $scope = AdminAccess::schoolScope();
        try {
            Response::json(200, ['grading_keys' => $this->gradingKeys->all($scope, SchoolMode::current())]);
        } catch (PDOException $exception) {
            error_log('SMIS grading key list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load grading keys right now.']);
        }
    }

    public function create(): never
    {
        $scope = AdminAccess::schoolScope();
        $data = $this->validate($this->readBody(), $scope);
        $mode = SchoolMode::current();
        if ($this->gradingKeys->hasOverlappingRange($data['school_id'], $mode, $data['level'], $data['min_score'], $data['max_score'])) {
            Response::json(409, ['message' => 'This score range overlaps another grading key for the selected school and mode.']);
        }
        try {
            $key = $this->gradingKeys->create($data, $mode);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') Response::json(409, ['message' => 'A grading key for that grade already exists for the selected school and mode.']);
            error_log('SMIS grading key create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to create the grading key right now.']);
        }
        ActivityLogger::record('grading_key_created', $key);
        Response::json(201, ['message' => 'Grading key created successfully.', 'grading_key' => $key]);
    }

    public function update(): never
    {
        $scope = AdminAccess::schoolScope();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $mode = SchoolMode::current();
        if ($this->gradingKeys->findById($id, $mode, $scope) === null) Response::json(404, ['message' => 'Grading key not found.']);
        $data = $this->validate($body, $scope);
        if ($this->gradingKeys->hasOverlappingRange($data['school_id'], $mode, $data['level'], $data['min_score'], $data['max_score'], $id)) {
            Response::json(409, ['message' => 'This score range overlaps another grading key for the selected school and mode.']);
        }
        try {
            $key = $this->gradingKeys->update($id, $data, $mode, $scope);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') Response::json(409, ['message' => 'A grading key for that grade already exists for the selected school and mode.']);
            error_log('SMIS grading key update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the grading key right now.']);
        }
        if ($key === null) Response::json(404, ['message' => 'Grading key not found.']);
        ActivityLogger::record('grading_key_updated', $key);
        Response::json(200, ['message' => 'Grading key updated successfully.', 'grading_key' => $key]);
    }

    public function delete(): never
    {
        $scope = AdminAccess::schoolScope();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $mode = SchoolMode::current();
        $existing = $this->gradingKeys->findById($id, $mode, $scope);
        try {
            $deleted = $this->gradingKeys->delete($id, $mode, $scope);
        } catch (PDOException $exception) {
            error_log('SMIS grading key delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the grading key right now.']);
        }
        if (!$deleted) Response::json(404, ['message' => 'Grading key not found.']);
        ActivityLogger::record('grading_key_deleted', $existing ?? ['id' => $id, 'school_mode' => $mode]);
        Response::json(200, ['message' => 'Grading key deleted successfully.']);
    }

    private function validate(array $body, ?int $schoolScope): array
    {
        $schoolId = $schoolScope;
        if ($schoolScope === null) {
            $rawSchoolId = filter_var($body['school_id'] ?? null, FILTER_VALIDATE_INT);
            if ($rawSchoolId === false || $rawSchoolId <= 0) Response::json(422, ['message' => 'Select a valid school.']);
            $schoolId = (int)$rawSchoolId;
        }
        AdminAccess::assertSchool((int)$schoolId, $schoolScope);
        if (!$this->gradingKeys->schoolExists((int)$schoolId)) Response::json(422, ['message' => 'Select a school that exists.']);

        $grade = trim((string)($body['grade'] ?? ''));
        $level = trim((string)($body['level'] ?? ''));
        $min = filter_var($body['min_score'] ?? null, FILTER_VALIDATE_INT);
        $max = filter_var($body['max_score'] ?? null, FILTER_VALIDATE_INT);
        $remark = trim((string)($body['remark'] ?? ''));
        if ($grade === '' || mb_strlen($grade) > 24) Response::json(422, ['message' => 'Grade is required and must be 24 characters or fewer.']);
        if (!in_array($level, ['senior', 'junior'], true)) Response::json(422, ['message' => 'Select senior or junior as the grading level.']);
        $validGrades = $level === 'senior' ? ['1', '2', '3', '4', '5', '6', '7', '8', '9'] : ['A', 'B', 'C', 'D', 'F'];
        if (!in_array(strtoupper($grade), $validGrades, true)) Response::json(422, ['message' => 'Select a grade valid for the chosen level.']);
        if ($min === false || $max === false || $min < 0 || $max > 100 || $min > $max) {
            Response::json(422, ['message' => 'Enter a valid score range between 0 and 100, with the minimum no greater than the maximum.']);
        }
        if ($remark === '' || mb_strlen($remark) > 120) Response::json(422, ['message' => 'Remark is required and must be 120 characters or fewer.']);
        return ['school_id' => $schoolId, 'level' => $level, 'grade' => strtoupper($grade), 'min_score' => $min, 'max_score' => $max, 'remark' => $remark];
    }

    private function readBody(): array
    {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) Response::json(400, ['message' => 'Invalid JSON request body.']);
        return $body;
    }

    private function validateId(mixed $raw): int
    {
        $id = filter_var($raw, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) Response::json(422, ['message' => 'A valid grading key ID is required.']);
        return (int)$id;
    }
}
