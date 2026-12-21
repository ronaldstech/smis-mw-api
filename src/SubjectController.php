<?php
declare(strict_types=1);

namespace Smis\Subject;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\SubjectRepository;
use Smis\Database\ActivityLogger;
use Smis\Http\Response;
use Smis\SchoolMode;

final class SubjectController
{
    private const DEPARTMENTS = ['Sciences', 'Humanities', 'Languages'];
    private const STATUSES = ['Active', 'Inactive'];

    public function __construct(private readonly SubjectRepository $subjects)
    {
    }

    public function index(): never
    {
        AdminAccess::schoolScope();
        try {
            Response::json(200, ['subjects' => $this->subjects->all(SchoolMode::current())]);
        } catch (PDOException $exception) {
            error_log('SMIS subjects list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load subjects right now.']);
        }
    }

    public function create(): never
    {
        AdminAccess::schoolScope();
        $data = $this->validate($this->readBody());
        try {
            $subject = $this->subjects->create($data, SchoolMode::current());
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') Response::json(409, ['message' => 'A subject with that code already exists in this mode.']);
            error_log('SMIS subject create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to create the subject right now.']);
        }
        ActivityLogger::record('subject_created', $subject);
        Response::json(201, ['message' => 'Subject created successfully.', 'subject' => $subject]);
    }

    public function update(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $mode = SchoolMode::current();
        $existing = $this->subjects->findById($id, $mode);
        if ($existing === null) Response::json(404, ['message' => 'Subject not found.']);
        $data = $this->validate($body);
        if ($schoolScope !== null && $data['subject_name'] !== $existing['subject_name']) {
            Response::json(403, ['message' => 'Only system administrators can edit subject names.']);
        }
        try {
            $subject = $this->subjects->update($id, $data, $mode);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') Response::json(409, ['message' => 'A subject with that code already exists in this mode.']);
            error_log('SMIS subject update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the subject right now.']);
        }
        if ($subject === null) Response::json(404, ['message' => 'Subject not found.']);
        ActivityLogger::record('subject_updated', $subject);
        Response::json(200, ['message' => 'Subject updated successfully.', 'subject' => $subject]);
    }

    public function delete(): never
    {
        AdminAccess::requireSystemAdmin();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $mode = SchoolMode::current();
        $existing = $this->subjects->findById($id, $mode);
        try {
            $deleted = $this->subjects->delete($id, $mode);
        } catch (PDOException $exception) {
            error_log('SMIS subject delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the subject right now.']);
        }
        if (!$deleted) Response::json(404, ['message' => 'Subject not found.']);
        ActivityLogger::record('subject_deleted', $existing ?? ['id' => $id, 'school_mode' => $mode]);
        Response::json(200, ['message' => 'Subject deleted successfully.']);
    }

    private function validate(array $body): array
    {
        $code = strtoupper(trim((string)($body['subject_code'] ?? '')));
        $name = trim((string)($body['subject_name'] ?? ''));
        $department = trim((string)($body['department'] ?? ''));
        $status = trim((string)($body['status'] ?? 'Active'));

        if ($code === '' || mb_strlen($code) > 24) Response::json(422, ['message' => 'Subject code is required and must be 24 characters or fewer.']);
        if ($name === '' || mb_strlen($name) > 120) Response::json(422, ['message' => 'Subject name is required and must be 120 characters or fewer.']);
        if (!in_array($department, self::DEPARTMENTS, true)) Response::json(422, ['message' => 'Select Sciences, Humanities, or Languages as the department.']);
        if (!in_array($status, self::STATUSES, true)) Response::json(422, ['message' => 'Select Active or Inactive as the subject status.']);

        return ['subject_code' => $code, 'subject_name' => $name, 'department' => $department, 'status' => $status];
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
        if ($id === false || $id <= 0) Response::json(422, ['message' => 'A valid subject ID is required.']);
        return (int)$id;
    }
}
