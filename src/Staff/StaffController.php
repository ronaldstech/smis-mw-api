<?php
declare(strict_types=1);

namespace Smis\Staff;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\StaffRepository;
use Smis\Database\ActivityLogger;
use Smis\Http\Response;

final class StaffController
{
    private const ALLOWED_ROLES = ['Teacher', 'Head Teacher', 'Deputy Head', 'Administrator', 'System Administrator', 'School Administrator', 'Support Staff'];
    private const ALLOWED_STATUSES = ['Active', 'On Leave', 'Inactive'];

    public function __construct(private readonly StaffRepository $staff)
    {
    }

    public function index(): never
    {
        $schoolScope = AdminAccess::schoolScope();

        try {
            $records = $this->staff->all($schoolScope);
        } catch (PDOException $exception) {
            error_log('SMIS staff list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load staff right now.']);
        }

        Response::json(200, ['staff' => $records]);
    }

    public function create(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readJsonBody();
        $data = $this->validatePayload($body, true);
        AdminAccess::assertSchool((int)$data['school_id'], $schoolScope);
        $this->assertRoleAllowedForScope($data['role'], $schoolScope);

        try {
            $member = $this->staff->create($data);
        } catch (PDOException $exception) {
            if ($this->isDuplicateEntry($exception)) {
                Response::json(409, ['message' => 'The staff number or email is already in use.']);
            }
            error_log('SMIS staff create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to create the staff record right now.']);
        } catch (\InvalidArgumentException $exception) {
            Response::json(422, ['message' => $exception->getMessage()]);
        } catch (\RuntimeException $exception) {
            error_log('SMIS staff number generation failed: ' . $exception->getMessage());
            Response::json(503, ['message' => 'Unable to generate a staff number right now. Please try again.']);
        }

        ActivityLogger::record('staff_created', [
            'id' => $member['id'] ?? null,
            'staff_number' => $member['staff_number'] ?? null,
            'full_name' => $member['full_name'] ?? null,
            'role' => $member['role'] ?? $data['role'],
            'school_id' => $data['school_id'],
        ]);

        Response::json(201, ['message' => 'Staff member created successfully.', 'staff' => $member]);
    }

    public function update(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);
        $data = $this->validatePayload($body);
        $current = $this->staff->findById($id);
        if ($current === null) Response::json(404, ['message' => 'Staff member not found.']);
        if ($schoolScope !== null) {
            AdminAccess::assertSchool((int)$data['school_id'], $schoolScope);
            $existing = $this->staff->findById($id);
            if ($existing === null) Response::json(404, ['message' => 'Staff member not found.']);
            AdminAccess::assertSchool((int)$existing['school_id'], $schoolScope);
            $this->assertRoleAllowedForScope((string)$existing['role'], $schoolScope);
        }
        $this->assertRoleAllowedForScope($data['role'], $schoolScope);

        try {
            $member = $this->staff->update($id, $data);
        } catch (PDOException $exception) {
            if ($this->isDuplicateEntry($exception)) {
                Response::json(409, ['message' => 'A staff member with that staff number already exists.']);
            }
            error_log('SMIS staff update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the staff record right now.']);
        }

        if ($member === null) {
            Response::json(404, ['message' => 'Staff member not found.']);
        }

        ActivityLogger::record('staff_updated', [
            'id' => $member['id'] ?? $id,
            'staff_number' => $member['staff_number'] ?? $current['staff_number'] ?? null,
            'full_name' => $member['full_name'] ?? null,
            'role' => $member['role'] ?? $data['role'],
            'school_id' => $data['school_id'],
            'changes' => $data,
        ]);

        Response::json(200, ['message' => 'Staff member updated successfully.', 'staff' => $member]);
    }

    public function delete(): never
    {
        $schoolScope = AdminAccess::schoolScope();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);

        try {
            $current = $this->staff->findById($id);
            if ($current === null) Response::json(404, ['message' => 'Staff member not found.']);
            if ($schoolScope !== null) {
                $existing = $this->staff->findById($id);
                if ($existing === null) Response::json(404, ['message' => 'Staff member not found.']);
                AdminAccess::assertSchool((int)$existing['school_id'], $schoolScope);
                $this->assertRoleAllowedForScope((string)$existing['role'], $schoolScope);
            }
            $deleted = $this->staff->delete($id);
        } catch (PDOException $exception) {
            error_log('SMIS staff delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the staff record right now.']);
        }

        if (!$deleted) {
            Response::json(404, ['message' => 'Staff member not found.']);
        }

        ActivityLogger::record('staff_deleted', [
            'id' => $id,
            'staff_number' => $current['staff_number'] ?? null,
            'full_name' => $current['full_name'] ?? null,
            'role' => $current['role'] ?? null,
            'school_id' => $current['school_id'] ?? null,
        ]);

        Response::json(200, ['message' => 'Staff member deleted successfully.']);
    }

    private function assertRoleAllowedForScope(string $role, ?int $schoolScope): void
    {
        if ($schoolScope !== null && in_array($role, ['Administrator', 'System Administrator', 'School Administrator'], true)) {
            Response::json(403, ['message' => 'School administrators cannot assign administrator roles.']);
        }
    }

    private function readJsonBody(): array
    {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) {
            Response::json(400, ['message' => 'Invalid JSON request body.']);
        }
        return $body;
    }

    private function validateId(mixed $rawId): int
    {
        $id = filter_var($rawId, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) {
            Response::json(422, ['message' => 'A valid staff ID is required.']);
        }
        return (int)$id;
    }

    private function validatePayload(array $body, bool $creating = false): array
    {
        $staffNumber = trim((string)($body['staff_number'] ?? ''));
        $fullName = trim((string)($body['full_name'] ?? ''));
        $role = trim((string)($body['role'] ?? 'Teacher'));
        $department = trim((string)($body['department'] ?? ''));
        $rawSchoolId = $body['school_id'] ?? null;
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $phone = trim((string)($body['phone'] ?? ''));
        $status = trim((string)($body['status'] ?? 'Active'));

        if ($fullName === '' || mb_strlen($fullName) > 120) {
            Response::json(422, ['message' => 'Full name is required and must be 120 characters or fewer.']);
        }
        if ((!$creating && $staffNumber === '') || mb_strlen($staffNumber) > 40) {
            Response::json(422, ['message' => 'Staff number is required and must be 40 characters or fewer.']);
        }
        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            Response::json(422, ['message' => 'Select a valid staff role.']);
        }
        if ($role === 'System Administrator') {
            $department = '';
        }
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            Response::json(422, ['message' => 'Select a valid staff status (Active, On Leave, or Inactive).']);
        }
        if (mb_strlen($department) > 100 || mb_strlen($phone) > 40) {
            Response::json(422, ['message' => 'One or more fields exceed the maximum allowed length.']);
        }
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254)) {
            Response::json(422, ['message' => 'Enter a valid email address.']);
        }

        $schoolId = null;
        if ($rawSchoolId !== null && $rawSchoolId !== '') {
            $parsedSchoolId = filter_var($rawSchoolId, FILTER_VALIDATE_INT);
            if ($parsedSchoolId === false || $parsedSchoolId <= 0) {
                Response::json(422, ['message' => 'Select a valid school.']);
            }
            $schoolId = (int)$parsedSchoolId;
        }
        if ($role === 'System Administrator') {
            $schoolId = null;
        } elseif ($schoolId === null) {
            Response::json(422, ['message' => 'Select a school for this staff member.']);
        }

        return [
            'staff_number' => $staffNumber,
            'full_name' => $fullName,
            'role' => $role,
            'department' => $department,
            'school_id' => $schoolId,
            'email' => $email,
            'phone' => $phone,
            'status' => $status,
        ];
    }

    private function isDuplicateEntry(PDOException $exception): bool
    {
        return $exception->getCode() === '23000';
    }
}
