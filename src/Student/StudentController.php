<?php
declare(strict_types=1);

namespace Smis\Student;

use DateTimeImmutable;
use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\StudentRepository;
use Smis\Database\ActivityLogger;
use Smis\Http\Response;
use Smis\SchoolMode;

final class StudentController
{
    private const GENDERS = ['Female', 'Male', 'Other'];
    private const STATUSES = ['Active', 'Inactive', 'Graduated', 'Transferred'];

    public function __construct(private readonly StudentRepository $students)
    {
    }

    public function index(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        try {
            $students = $this->students->all($schoolScope);
        } catch (PDOException $exception) {
            error_log('SMIS students list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load students right now.']);
        }
        Response::json(200, ['students' => $students]);
    }

    public function create(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $data = $this->validatePayload($this->readJsonBody());
        $data['school_mode'] = SchoolMode::current();
        AdminAccess::assertSchool($data['school_id'], $schoolScope);
        try {
            $student = $this->students->create($data);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') {
                Response::json(409, ['message' => 'A student with that student number already exists.']);
            }
            error_log('SMIS student create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to create the student record right now.']);
        } catch (\InvalidArgumentException $exception) {
            Response::json(422, ['message' => $exception->getMessage()]);
        } catch (\RuntimeException $exception) {
            error_log('SMIS student number generation failed: ' . $exception->getMessage());
            Response::json(503, ['message' => 'Unable to generate a student number right now. Please try again.']);
        }
        ActivityLogger::record('student_created', [
            'id' => $student['id'] ?? null,
            'student_number' => $student['student_number'] ?? null,
            'full_name' => $student['full_name'] ?? trim($data['first_name'] . ' ' . $data['last_name']),
            'school_id' => $data['school_id'],
            'school_mode' => $data['school_mode'],
        ]);
        Response::json(201, ['message' => 'Student enrolled successfully.', 'student' => $student]);
    }

    public function update(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);
        $data = $this->validatePayload($body);
        $data['school_mode'] = SchoolMode::current();
        $current = $this->students->findById($id);
        if ($current === null) Response::json(404, ['message' => 'Student not found.']);
        try {
            if ($schoolScope !== null) {
                $existing = $this->students->findById($id);
                if ($existing === null) Response::json(404, ['message' => 'Student not found.']);
                AdminAccess::assertSchool($existing['school_id'], $schoolScope);
                AdminAccess::assertSchool($data['school_id'], $schoolScope);
            }
            $student = $this->students->update($id, $data);
        } catch (PDOException $exception) {
            error_log('SMIS student update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the student record right now.']);
        } catch (\InvalidArgumentException $exception) {
            Response::json(422, ['message' => $exception->getMessage()]);
        }
        if ($student === null) Response::json(404, ['message' => 'Student not found.']);
        ActivityLogger::record('student_updated', [
            'id' => $student['id'] ?? $id,
            'student_number' => $student['student_number'] ?? $current['student_number'] ?? null,
            'full_name' => $student['full_name'] ?? trim($data['first_name'] . ' ' . $data['last_name']),
            'school_id' => $data['school_id'],
            'school_mode' => $data['school_mode'],
            'changes' => $data,
        ]);
        Response::json(200, ['message' => 'Student updated successfully.', 'student' => $student]);
    }

    public function delete(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);
        try {
            $current = $this->students->findById($id);
            if ($current === null) Response::json(404, ['message' => 'Student not found.']);
            if ($schoolScope !== null) {
                $existing = $this->students->findById($id);
                if ($existing === null) Response::json(404, ['message' => 'Student not found.']);
                AdminAccess::assertSchool($existing['school_id'], $schoolScope);
            }
            $deleted = $this->students->delete($id);
        } catch (PDOException $exception) {
            error_log('SMIS student delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the student record right now.']);
        }
        if (!$deleted) Response::json(404, ['message' => 'Student not found.']);
        ActivityLogger::record('student_deleted', [
            'id' => $id,
            'student_number' => $current['student_number'] ?? null,
            'full_name' => $current['full_name'] ?? null,
            'school_id' => $current['school_id'] ?? null,
            'school_mode' => $current['school_mode'] ?? SchoolMode::current(),
        ]);
        Response::json(200, ['message' => 'Student deleted successfully.']);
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
        if ($id === false || $id <= 0) Response::json(422, ['message' => 'A valid student ID is required.']);
        return (int)$id;
    }

    private function validatePayload(array $body): array
    {
        $firstName = trim((string)($body['first_name'] ?? ''));
        $lastName = trim((string)($body['last_name'] ?? ''));
        $middleName = trim((string)($body['middle_name'] ?? ''));
        $gender = trim((string)($body['gender'] ?? ''));
        $dateOfBirth = trim((string)($body['date_of_birth'] ?? ''));
        $grade = trim((string)($body['grade'] ?? ''));
        $schoolId = filter_var($body['school_id'] ?? null, FILTER_VALIDATE_INT);
        $guardianName = trim((string)($body['guardian_name'] ?? ''));
        $guardianPhone = trim((string)($body['guardian_phone'] ?? ''));
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $status = trim((string)($body['status'] ?? 'Active'));

        if ($firstName === '' || mb_strlen($firstName) > 60 || $lastName === '' || mb_strlen($lastName) > 60 || mb_strlen($middleName) > 60) {
            Response::json(422, ['message' => 'First and last names are required; each name must be 60 characters or fewer.']);
        }
        $combinedName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName])));
        if (mb_strlen($combinedName) > 120) {
            Response::json(422, ['message' => 'The combined student name must be 120 characters or fewer.']);
        }
        if (!in_array($gender, self::GENDERS, true)) Response::json(422, ['message' => 'Select a valid gender.']);
        if ($grade === '' || mb_strlen($grade) > 40) {
            Response::json(422, ['message' => 'Grade or class is required and must be 40 characters or fewer.']);
        }
        if ($schoolId === false || $schoolId <= 0) Response::json(422, ['message' => 'Select a valid school.']);
        if (mb_strlen($guardianName) > 120 || mb_strlen($guardianPhone) > 40) {
            Response::json(422, ['message' => 'Guardian details exceed the maximum allowed length.']);
        }
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254)) {
            Response::json(422, ['message' => 'Enter a valid student email address.']);
        }
        if (!in_array($status, self::STATUSES, true)) Response::json(422, ['message' => 'Select a valid student status.']);
        if ($dateOfBirth !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateOfBirth);
            if ($date === false || $date->format('Y-m-d') !== $dateOfBirth || $dateOfBirth > date('Y-m-d')) {
                Response::json(422, ['message' => 'Enter a valid date of birth that is not in the future.']);
            }
        }

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'middle_name' => $middleName,
            'gender' => $gender,
            'date_of_birth' => $dateOfBirth,
            'grade' => $grade,
            'school_id' => (int)$schoolId,
            'guardian_name' => $guardianName,
            'guardian_phone' => $guardianPhone,
            'email' => $email,
            'status' => $status,
        ];
    }
}
