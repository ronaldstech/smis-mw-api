<?php
declare(strict_types=1);

namespace Smis\School;

use PDOException;
use Smis\Database\SchoolRepository;
use Smis\Http\Response;

final class SchoolController
{
    private const ALLOWED_TYPES = ['Primary', 'Secondary', 'Combined'];
    private const ALLOWED_STATUSES = ['Active', 'Inactive'];

    public function __construct(private readonly SchoolRepository $schools)
    {
    }

    public function index(): never
    {
        $this->requireAdmin();

        try {
            $records = $this->schools->all();
        } catch (PDOException $exception) {
            error_log('SMIS schools list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load schools right now.']);
        }

        Response::json(200, ['schools' => $records]);
    }

    public function create(): never
    {
        $this->requireAdmin();
        $body = $this->readJsonBody();
        $data = $this->validatePayload($body);

        try {
            $school = $this->schools->create($data);
        } catch (PDOException $exception) {
            if ($this->isDuplicateEntry($exception)) {
                Response::json(409, ['message' => 'A school with that code already exists.']);
            }
            error_log('SMIS school create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to create the school right now.']);
        }

        Response::json(201, ['message' => 'School created successfully.', 'school' => $school]);
    }

    public function update(): never
    {
        $this->requireAdmin();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);
        $data = $this->validatePayload($body);

        try {
            $school = $this->schools->update($id, $data);
        } catch (PDOException $exception) {
            if ($this->isDuplicateEntry($exception)) {
                Response::json(409, ['message' => 'A school with that code already exists.']);
            }
            error_log('SMIS school update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the school right now.']);
        }

        if ($school === null) {
            Response::json(404, ['message' => 'School not found.']);
        }

        Response::json(200, ['message' => 'School updated successfully.', 'school' => $school]);
    }

    public function delete(): never
    {
        $this->requireAdmin();
        $body = $this->readJsonBody();
        $id = $this->validateId($body['id'] ?? null);

        try {
            $deleted = $this->schools->delete($id);
        } catch (PDOException $exception) {
            error_log('SMIS school delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the school right now.']);
        }

        if (!$deleted) {
            Response::json(404, ['message' => 'School not found.']);
        }

        Response::json(200, ['message' => 'School deleted successfully.']);
    }

    private function requireAdmin(): void
    {
        if (!isset($_SESSION['user'])) {
            Response::json(401, ['message' => 'Please sign in.']);
        }

        $role = strtolower(trim((string)($_SESSION['user']['role'] ?? '')));
        if ($role !== 'admin') {
            Response::json(403, ['message' => 'Administrator access required.']);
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
            Response::json(422, ['message' => 'A valid school ID is required.']);
        }
        return (int)$id;
    }

    private function validatePayload(array $body): array
    {
        $code = trim((string)($body['code'] ?? ''));
        $name = trim((string)($body['name'] ?? ''));
        $type = trim((string)($body['type'] ?? 'Secondary'));
        $district = trim((string)($body['district'] ?? ''));
        $address = trim((string)($body['address'] ?? ''));
        $principal = trim((string)($body['principal'] ?? ''));
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $phone = trim((string)($body['phone'] ?? ''));
        $status = trim((string)($body['status'] ?? 'Active'));

        if ($name === '' || mb_strlen($name) > 160) {
            Response::json(422, ['message' => 'School name is required and must be 160 characters or fewer.']);
        }
        if ($code === '' || mb_strlen($code) > 40) {
            Response::json(422, ['message' => 'School code is required and must be 40 characters or fewer.']);
        }
        if (!in_array($type, self::ALLOWED_TYPES, true)) {
            Response::json(422, ['message' => 'Select a valid school type (Primary, Secondary, or Combined).']);
        }
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            Response::json(422, ['message' => 'Select a valid school status (Active or Inactive).']);
        }
        if (mb_strlen($district) > 100 || mb_strlen($address) > 255 || mb_strlen($principal) > 120 || mb_strlen($phone) > 40) {
            Response::json(422, ['message' => 'One or more fields exceed the maximum allowed length.']);
        }
        if ($email !== '' && (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 254)) {
            Response::json(422, ['message' => 'Enter a valid email address.']);
        }

        return [
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'district' => $district,
            'address' => $address,
            'principal' => $principal,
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
