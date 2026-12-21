<?php
declare(strict_types=1);

namespace Smis\Settings;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\AcademicYearRepository;
use Smis\Database\ActivityLogger;
use Smis\Http\Response;
use Smis\SchoolMode;

final class AcademicYearController
{
    private const STATUSES = ['Planned', 'Active', 'Completed'];

    public function __construct(private readonly AcademicYearRepository $years)
    {
    }

    public function index(): never
    {
        $scope = AdminAccess::schoolScope();
        try {
            Response::json(200, ['academic_years' => $this->years->all($scope)]);
        } catch (PDOException $exception) {
            error_log('SMIS academic years list failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load academic years right now.']);
        }
    }

    public function create(): never
    {
        $scope = AdminAccess::schoolScope();
        $data = $this->validate($this->readBody(), $scope);
        $data['school_mode'] = SchoolMode::current();
        try {
            $year = $this->years->create($data);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') Response::json(409, ['message' => 'That academic year already exists for this school.']);
            error_log('SMIS academic year create failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to create the academic year right now.']);
        }
        ActivityLogger::record('academic_year_created', $year);
        Response::json(201, ['message' => 'Academic year created successfully.', 'academic_year' => $year]);
    }

    public function update(): never
    {
        $scope = AdminAccess::schoolScope();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $existing = $this->years->findById($id);
        if ($existing === null) Response::json(404, ['message' => 'Academic year not found.']);
        AdminAccess::assertSchool($existing['school_id'], $scope);
        $data = $this->validate($body, $scope);
        $data['school_mode'] = SchoolMode::current();
        try {
            $year = $this->years->update($id, $data);
        } catch (\DomainException $exception) {
            Response::json(409, ['message' => $exception->getMessage()]);
        } catch (PDOException $exception) {
            if ($exception->getCode() === '23000') Response::json(409, ['message' => 'That academic year already exists for this school.']);
            error_log('SMIS academic year update failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to update the academic year right now.']);
        }
        if ($year === null) Response::json(404, ['message' => 'Academic year not found.']);
        ActivityLogger::record('academic_year_updated', $year);
        Response::json(200, ['message' => 'Academic year updated successfully.', 'academic_year' => $year]);
    }

    public function delete(): never
    {
        $scope = AdminAccess::schoolScope();
        $body = $this->readBody();
        $id = $this->validateId($body['id'] ?? null);
        $existing = $this->years->findById($id);
        if ($existing === null) Response::json(404, ['message' => 'Academic year not found.']);
        AdminAccess::assertSchool($existing['school_id'], $scope);
        try {
            $deleted = $this->years->delete($id);
        } catch (\DomainException $exception) {
            Response::json(409, ['message' => $exception->getMessage()]);
        } catch (PDOException $exception) {
            error_log('SMIS academic year delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the academic year right now.']);
        }
        if (!$deleted) Response::json(404, ['message' => 'Academic year not found.']);
        ActivityLogger::record('academic_year_deleted', $existing);
        Response::json(200, ['message' => 'Academic year deleted successfully.']);
    }

    private function validate(array $body, ?int $scope): array
    {
        $schoolId = $scope;
        if ($scope === null) {
            $raw = filter_var($body['school_id'] ?? null, FILTER_VALIDATE_INT);
            if ($raw === false || $raw <= 0) Response::json(422, ['message' => 'Select a school for this academic year.']);
            $schoolId = (int)$raw;
        }
        if (!$this->years->schoolExists((int)$schoolId)) Response::json(422, ['message' => 'Select a school that exists.']);
        $label = trim((string)($body['year_label'] ?? ''));
        if (preg_match('/^(20\d{2})(?:\s*[-\/]\s*(?:20)?\d{2})?$/', $label, $matches) !== 1) {
            Response::json(422, ['message' => 'Enter an academic year such as 2026/2027.']);
        }
        $startDate = trim((string)($body['start_date'] ?? ''));
        $endDate = trim((string)($body['end_date'] ?? ''));
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $endDate);
        if ($start === false || $start->format('Y-m-d') !== $startDate || $end === false || $end->format('Y-m-d') !== $endDate || $start >= $end) {
            Response::json(422, ['message' => 'Enter valid start and end dates, with the end date after the start date.']);
        }
        $status = trim((string)($body['status'] ?? 'Planned'));
        if (!in_array($status, self::STATUSES, true)) Response::json(422, ['message' => 'Select Planned, Active, or Completed.']);
        return ['school_id' => $schoolId, 'academic_year' => (int)$matches[1], 'year_label' => $label,
            'start_date' => $startDate, 'end_date' => $endDate, 'status' => $status];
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
        if ($id === false || $id <= 0) Response::json(422, ['message' => 'A valid academic year ID is required.']);
        return (int)$id;
    }
}
