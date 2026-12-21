<?php
declare(strict_types=1);

namespace Smis\Subject;

use PDOException;
use Smis\Auth\AdminAccess;
use Smis\Database\MarkRepository;
use Smis\Http\Response;

final class MarkController
{
    public function __construct(private readonly MarkRepository $marks)
    {
    }

    public function index(): never
    {
        $context = AdminAccess::staffContext();
        $assignmentId = filter_var($_GET['subject_teacher_id'] ?? null, FILTER_VALIDATE_INT);
        if ($assignmentId === false || $assignmentId <= 0) {
            Response::json(422, ['message' => 'Select a valid subject teacher assignment.']);
        }

        try {
            $assignment = $this->marks->findAssignment((int)$assignmentId);
            if ($assignment === null) {
                Response::json(404, ['message' => 'Subject teacher assignment not found.']);
            }
            AdminAccess::assertAssignmentAccess($assignment, $context);

            $roster = $this->marks->rosterWithMarks($assignment);
            $gradingRules = $this->marks->gradingRulesForAssignment($assignment);
        } catch (PDOException $exception) {
            error_log('SMIS marks load failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to load marks right now.']);
        }

        Response::json(200, [
            'assignment' => $assignment,
            'students' => $roster,
            'grading_rules' => $gradingRules,
        ]);
    }

    public function save(): never
    {
        $context = AdminAccess::staffContext();
        $body = $this->readBody();
        $assignmentId = filter_var($body['subject_teacher_id'] ?? null, FILTER_VALIDATE_INT);
        if ($assignmentId === false || $assignmentId <= 0) {
            Response::json(422, ['message' => 'Select a valid subject teacher assignment.']);
        }

        $rawEntries = $body['entries'] ?? null;
        if (!is_array($rawEntries) || count($rawEntries) === 0) {
            Response::json(422, ['message' => 'Provide at least one student mark to save.']);
        }

        try {
            $assignment = $this->marks->findAssignment((int)$assignmentId);
            if ($assignment === null) {
                Response::json(404, ['message' => 'Subject teacher assignment not found.']);
            }
            AdminAccess::assertAssignmentAccess($assignment, $context);

            $validatedEntries = [];
            foreach ($rawEntries as $entry) {
                if (!is_array($entry)) {
                    Response::json(422, ['message' => 'Each mark entry must be an object.']);
                }
                $studentId = filter_var($entry['student_id'] ?? null, FILTER_VALIDATE_INT);
                if ($studentId === false || $studentId <= 0 || !$this->marks->studentBelongsToAssignment((int)$studentId, $assignment)) {
                    Response::json(422, ['message' => 'One or more students do not belong to this class and school.']);
                }

                $rawScore = $entry['score'] ?? null;
                if ($rawScore === null || $rawScore === '') {
                    $validatedEntries[] = ['student_id' => (int)$studentId, 'score' => null];
                    continue;
                }

                if (!is_numeric($rawScore)) {
                    Response::json(422, ['message' => 'Scores must be numeric values between 0 and 100.']);
                }
                $score = (float)$rawScore;
                if ($score < 0 || $score > 100) {
                    Response::json(422, ['message' => 'Scores must be between 0 and 100.']);
                }

                $validatedEntries[] = ['student_id' => (int)$studentId, 'score' => $score];
            }

            $userId = isset($_SESSION['user']['id']) ? (int)$_SESSION['user']['id'] : null;
            $savedCount = $this->marks->saveBatch($assignment, $validatedEntries, $userId);
            $roster = $this->marks->rosterWithMarks($assignment);
        } catch (PDOException $exception) {
            error_log('SMIS marks save failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to save marks right now.']);
        }

        Response::json(200, [
            'message' => sprintf('%d mark%s saved successfully.', $savedCount, $savedCount === 1 ? '' : 's'),
            'saved_count' => $savedCount,
            'students' => $roster,
        ]);
    }

    public function delete(): never
    {
        $context = AdminAccess::staffContext();
        $body = $this->readBody();
        $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) {
            Response::json(422, ['message' => 'A valid mark ID is required.']);
        }

        try {
            $existing = $this->marks->findMarkById((int)$id);
            if ($existing === null) {
                Response::json(404, ['message' => 'Mark record not found.']);
            }
            AdminAccess::assertAssignmentAccess($existing, $context);
            $deleted = $this->marks->deleteMark((int)$id);
        } catch (PDOException $exception) {
            error_log('SMIS mark delete failed: ' . $exception->getMessage());
            Response::json(500, ['message' => 'Unable to delete the mark right now.']);
        }

        if (!$deleted) {
            Response::json(404, ['message' => 'Mark record not found.']);
        }

        Response::json(200, ['message' => 'Mark cleared successfully.']);
    }

    private function readBody(): array
    {
        $body = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($body)) {
            Response::json(400, ['message' => 'Invalid JSON request body.']);
        }
        return $body;
    }
}
