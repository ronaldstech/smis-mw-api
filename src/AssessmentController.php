<?php
declare(strict_types=1);

namespace Smis\Settings;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\AssessmentRepository;
use Smis\Http\Response;
use Smis\SchoolMode;

final class AssessmentController
{
    public function __construct(private readonly AssessmentRepository $assessments) {}

    public function index(): never
    {
        $context = AdminAccess::staffContext();
        $schoolId = isset($_GET['school_id']) ? filter_var($_GET['school_id'], FILTER_VALIDATE_INT) : null;
        if ($schoolId === false || ($schoolId !== null && $schoolId <= 0)) Response::json(422, ['message' => 'Select a valid school.']);
        if ($context['school_id'] !== null) {
            if ($schoolId !== null && (int)$schoolId !== (int)$context['school_id']) Response::json(403, ['message' => 'You can only view assessments for your assigned school.']);
            $schoolId = (int)$context['school_id'];
        }
        try { $rows = $this->assessments->all($schoolId ?: null, SchoolMode::current()); }
        catch (PDOException $exception) { error_log('SMIS assessment list failed: ' . $exception->getMessage()); Response::json(500, ['message' => 'Unable to load assessments right now.']); }
        Response::json(200, ['assessments' => $rows]);
    }

    public function create(): never
    {
        AdminAccess::requireSystemAdmin();
        $input = $this->validatedBody();
        if ($this->assessments->totalWeight($input['school_id'], SchoolMode::current()) + $input['weight'] > 100.0001) Response::json(422, ['message' => 'The active assessment weights for a school cannot exceed 100%.']);
        try { $assessment = $this->assessments->create($input, SchoolMode::current()); }
        catch (PDOException $exception) { error_log('SMIS assessment create failed: ' . $exception->getMessage()); Response::json(409, ['message' => 'Unable to create assessment. Check for a duplicate name and confirm the school exists.']); }
        Response::json(201, ['assessment' => $assessment, 'message' => 'Assessment created.']);
    }

    public function update(): never
    {
        AdminAccess::requireSystemAdmin();
        $body = $this->readBody();
        $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) Response::json(422, ['message' => 'A valid assessment ID is required.']);
        $input = $this->validatedBody($body);
        if ($this->assessments->totalWeight($input['school_id'], SchoolMode::current(), (int)$id) + $input['weight'] > 100.0001) Response::json(422, ['message' => 'The active assessment weights for a school cannot exceed 100%.']);
        $existing = $this->assessments->find((int)$id, SchoolMode::current());
        if ($existing === null) Response::json(404, ['message' => 'Assessment not found.']);
        if ((int)$existing['school_id'] !== $input['school_id'] && $this->assessments->hasScores((int)$id, SchoolMode::current())) Response::json(409, ['message' => 'An assessment with saved marks cannot be moved to another school.']);
        try { $assessment = $this->assessments->update((int)$id, $input, SchoolMode::current()); }
        catch (PDOException $exception) { error_log('SMIS assessment update failed: ' . $exception->getMessage()); Response::json(409, ['message' => 'Unable to update assessment. Check for a duplicate name and confirm the school exists.']); }
        if ($assessment === null) Response::json(404, ['message' => 'Assessment not found.']);
        Response::json(200, ['assessment' => $assessment, 'message' => 'Assessment updated.']);
    }

    public function delete(): never
    {
        AdminAccess::requireSystemAdmin();
        $body = $this->readBody();
        $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) Response::json(422, ['message' => 'A valid assessment ID is required.']);
        try { $deleted = $this->assessments->delete((int)$id, SchoolMode::current()); }
        catch (PDOException $exception) { error_log('SMIS assessment delete failed: ' . $exception->getMessage()); Response::json(500, ['message' => 'Unable to delete assessment right now.']); }
        if (!$deleted) Response::json(409, ['message' => 'This assessment has saved marks or no longer exists. Assessments with saved marks cannot be deleted.']);
        Response::json(200, ['message' => 'Assessment deleted.']);
    }

    private function validatedBody(?array $body = null): array
    {
        $body ??= $this->readBody();
        $schoolId = filter_var($body['school_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string)($body['name'] ?? ''));
        $weight = $body['weight'] ?? null;
        $maxScore = $body['max_score'] ?? null;
        if ($schoolId === false || $schoolId <= 0 || $name === '' || mb_strlen($name) > 80 || !is_numeric($weight) || (float)$weight <= 0 || (float)$weight > 100 || !is_numeric($maxScore) || (float)$maxScore <= 0) {
            Response::json(422, ['message' => 'Provide a school, assessment name, weight above 0 and at most 100, and a positive maximum score.']);
        }
        return ['school_id' => (int)$schoolId, 'name' => $name, 'weight' => (float)$weight, 'max_score' => (float)$maxScore];
    }

    private function readBody(): array
    {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) Response::json(400, ['message' => 'Invalid JSON request body.']);
        return $body;
    }
}
