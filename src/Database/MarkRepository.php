<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;
use Smis\SchoolMode;

final class MarkRepository
{
    private bool $tableEnsured = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureTable(): void
    {
        if ($this->tableEnsured) {
            return;
        }

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS student_marks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                school_id BIGINT UNSIGNED NOT NULL,
                school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
                subject_teacher_id BIGINT UNSIGNED NOT NULL,
                academic_year_id BIGINT UNSIGNED NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                staff_id BIGINT UNSIGNED NOT NULL,
                student_id BIGINT UNSIGNED NOT NULL,
                class_level VARCHAR(40) NOT NULL,
                score DECIMAL(7,2) NULL,
                grade VARCHAR(24) NOT NULL DEFAULT '',
                remark VARCHAR(120) NOT NULL DEFAULT '',
                entered_by_user_id BIGINT UNSIGNED NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_student_marks_assignment_student (school_mode, subject_teacher_id, student_id),
                INDEX idx_student_marks_school_mode (school_mode, school_id),
                INDEX idx_student_marks_student (student_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $scoreColumn = $this->pdo->query("SELECT IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_marks' AND COLUMN_NAME = 'score'");
        if ($scoreColumn->fetchColumn() === 'NO') $this->pdo->exec('ALTER TABLE student_marks MODIFY score DECIMAL(7,2) NULL');
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS student_assessment_marks (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            school_id BIGINT UNSIGNED NOT NULL,
            school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
            subject_teacher_id BIGINT UNSIGNED NOT NULL,
            assessment_id BIGINT UNSIGNED NOT NULL,
            student_id BIGINT UNSIGNED NOT NULL,
            score DECIMAL(7,2) NOT NULL,
            entered_by_user_id BIGINT UNSIGNED NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_student_assessment_assignment (school_mode, subject_teacher_id, assessment_id, student_id),
            INDEX idx_student_assessment_school (school_mode, school_id),
            INDEX idx_student_assessment_student (student_id),
            CONSTRAINT fk_student_assessment_type FOREIGN KEY (assessment_id) REFERENCES assessments (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $this->tableEnsured = true;
    }

    public function findAssignment(int $subjectTeacherId): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT st.id, st.school_id, COALESCE(sc.name, '') AS school_name,
                    st.school_mode, st.academic_year_id,
                    COALESCE(ay.year_label, '') AS year_label,
                    st.subject_id,
                    COALESCE(sub.subject_code, '') AS subject_code,
                    COALESCE(sub.subject_name, '') AS subject_name,
                    st.staff_id,
                    COALESCE(sf.staff_number, '') AS staff_number,
                    COALESCE(sf.full_name, '') AS staff_name,
                    st.class_level, st.status
             FROM subject_teachers st
             LEFT JOIN schools sc ON sc.id = st.school_id
             LEFT JOIN academic_years ay ON ay.id = st.academic_year_id
             LEFT JOIN subjects sub ON sub.id = st.subject_id
             LEFT JOIN staff sf ON sf.id = st.staff_id
             WHERE st.id = :id AND st.school_mode = :school_mode
             LIMIT 1"
        );
        $statement->execute([
            'id' => $subjectTeacherId,
            'school_mode' => SchoolMode::current(),
        ]);
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['academic_year_id'] = (int)$row['academic_year_id'];
        $row['subject_id'] = (int)$row['subject_id'];
        $row['staff_id'] = (int)$row['staff_id'];
        return $row;
    }

    public function rosterWithMarks(array $assignment): array
    {
        $this->ensureTable();
        $mode = SchoolMode::current();

        $statement = $this->pdo->prepare(
            "SELECT stu.id AS student_id, stu.student_number, stu.full_name, stu.gender, stu.grade AS class_level,
                    m.id AS mark_id, m.score, m.grade, m.remark, m.updated_at
             FROM students stu
             LEFT JOIN student_marks m
               ON m.student_id = stu.id
              AND m.subject_teacher_id = :subject_teacher_id
              AND m.school_mode = :mark_mode
             WHERE stu.school_id = :school_id
               AND stu.school_mode = :student_mode
               AND stu.grade = :class_level
               AND stu.status = 'Active'
             ORDER BY stu.full_name ASC, stu.student_number ASC"
        );
        $statement->execute([
            'subject_teacher_id' => $assignment['id'],
            'mark_mode' => $mode,
            'school_id' => $assignment['school_id'],
            'student_mode' => $mode,
            'class_level' => $assignment['class_level'],
        ]);

        $rows = array_map(static function (array $row): array {
            return [
                'student_id' => (int)$row['student_id'],
                'student_number' => $row['student_number'],
                'full_name' => $row['full_name'],
                'gender' => $row['gender'],
                'class_level' => $row['class_level'],
                'mark_id' => $row['mark_id'] !== null ? (int)$row['mark_id'] : null,
                'score' => $row['score'] !== null ? (float)$row['score'] : null,
                'grade' => $row['grade'] ?? '',
                'remark' => $row['remark'] ?? '',
                'updated_at' => $row['updated_at'] ?? null,
                'assessment_scores' => [],
            ];
        }, $statement->fetchAll());
        $scores = $this->pdo->prepare('SELECT sam.student_id, sam.assessment_id, sam.score FROM student_assessment_marks sam JOIN assessments a ON a.id = sam.assessment_id AND a.school_mode = sam.school_mode WHERE sam.school_mode = :school_mode AND sam.subject_teacher_id = :subject_teacher_id AND sam.school_id = :school_id AND a.school_id = :assessment_school_id');
        $scores->execute(['school_mode' => $mode, 'subject_teacher_id' => $assignment['id'], 'school_id' => $assignment['school_id'], 'assessment_school_id' => $assignment['school_id']]);
        $byStudent = [];
        foreach ($scores->fetchAll() as $score) $byStudent[(int)$score['student_id']][] = ['assessment_id' => (int)$score['assessment_id'], 'score' => (float)$score['score']];
        foreach ($rows as &$row) $row['assessment_scores'] = $byStudent[$row['student_id']] ?? [];
        unset($row);
        return $rows;
    }

    public function gradingRulesForAssignment(array $assignment): array
    {
        $level = in_array($assignment['class_level'], ['Form 1', 'Form 2'], true) ? 'junior' : 'senior';
        $statement = $this->pdo->prepare(
            'SELECT id, level, grade, min_score, max_score, remark
             FROM grading_keys
             WHERE school_id = :school_id AND school_mode = :school_mode AND level = :level
             ORDER BY min_score DESC'
        );
        $statement->execute([
            'school_id' => $assignment['school_id'],
            'school_mode' => SchoolMode::current(),
            'level' => $level,
        ]);

        return array_map(static function (array $row): array {
            $row['id'] = (int)$row['id'];
            $row['min_score'] = (int)$row['min_score'];
            $row['max_score'] = (int)$row['max_score'];
            return $row;
        }, $statement->fetchAll());
    }

    public function studentBelongsToAssignment(int $studentId, array $assignment): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM students
             WHERE id = :id AND school_id = :school_id AND school_mode = :school_mode AND grade = :class_level"
        );
        $statement->execute([
            'id' => $studentId,
            'school_id' => $assignment['school_id'],
            'school_mode' => SchoolMode::current(),
            'class_level' => $assignment['class_level'],
        ]);
        return (int)$statement->fetchColumn() > 0;
    }

    public function saveBatch(array $assignment, array $entries, ?int $enteredByUserId): int
    {
        $this->ensureTable();
        $rules = $this->gradingRulesForAssignment($assignment);
        $mode = SchoolMode::current();

        $upsert = $this->pdo->prepare(
            'INSERT INTO student_marks
                (school_id, school_mode, subject_teacher_id, academic_year_id, subject_id, staff_id, student_id, class_level, score, grade, remark, entered_by_user_id)
             VALUES
                (:school_id, :school_mode, :subject_teacher_id, :academic_year_id, :subject_id, :staff_id, :student_id, :class_level, :score, :grade, :remark, :entered_by_user_id)
             ON DUPLICATE KEY UPDATE
                score = VALUES(score),
                grade = VALUES(grade),
                remark = VALUES(remark),
                entered_by_user_id = VALUES(entered_by_user_id),
                updated_at = CURRENT_TIMESTAMP'
        );

        $delete = $this->pdo->prepare(
            'DELETE FROM student_marks
             WHERE school_mode = :school_mode AND subject_teacher_id = :subject_teacher_id AND student_id = :student_id'
        );
        $upsertAssessment = $this->pdo->prepare('INSERT INTO student_assessment_marks (school_id, school_mode, subject_teacher_id, assessment_id, student_id, score, entered_by_user_id) VALUES (:school_id, :school_mode, :subject_teacher_id, :assessment_id, :student_id, :score, :entered_by_user_id) ON DUPLICATE KEY UPDATE score = VALUES(score), entered_by_user_id = VALUES(entered_by_user_id), updated_at = CURRENT_TIMESTAMP');
        $deleteAssessment = $this->pdo->prepare('DELETE FROM student_assessment_marks WHERE school_mode = :school_mode AND subject_teacher_id = :subject_teacher_id AND assessment_id = :assessment_id AND student_id = :student_id');
        $assessmentsStmt = $this->pdo->prepare("SELECT id, weight, max_score FROM assessments WHERE school_id = :school_id AND school_mode = :school_mode AND status = 'Active'");
        $assessmentsStmt->execute(['school_id' => $assignment['school_id'], 'school_mode' => $mode]);
        $activeAssessments = [];
        $assessmentWeightSum = 0.0;
        foreach ($assessmentsStmt->fetchAll() as $aRow) {
            $aId = (int)$aRow['id'];
            $weight = (float)$aRow['weight'];
            $activeAssessments[$aId] = ['weight' => $weight, 'max_score' => (float)$aRow['max_score']];
            $assessmentWeightSum += $weight;
        }
        $endTermWeight = max(0.0, 100.0 - $assessmentWeightSum);
        $studentAssessmentsStmt = $this->pdo->prepare('SELECT assessment_id, score FROM student_assessment_marks WHERE school_mode = :school_mode AND subject_teacher_id = :subject_teacher_id AND student_id = :student_id');

        $this->pdo->beginTransaction();
        $savedCount = 0;

        try {
            foreach ($entries as $entry) {
                $assessmentEntries = $entry['assessment_scores'] ?? [];
                foreach ($assessmentEntries as $assessmentEntry) {
                    $params = ['school_mode' => $mode, 'subject_teacher_id' => $assignment['id'], 'assessment_id' => $assessmentEntry['assessment_id'], 'student_id' => $entry['student_id']];
                    if ($assessmentEntry['score'] === null) $deleteAssessment->execute($params);
                    else $upsertAssessment->execute($params + ['school_id' => $assignment['school_id'], 'score' => number_format((float)$assessmentEntry['score'], 2, '.', ''), 'entered_by_user_id' => $enteredByUserId]);
                }

                $studentAssessmentsStmt->execute([
                    'school_mode' => $mode,
                    'subject_teacher_id' => $assignment['id'],
                    'student_id' => $entry['student_id'],
                ]);
                $savedAssessmentRows = $studentAssessmentsStmt->fetchAll();
                $assessmentWeighted = 0.0;
                $hasAnyAssessment = false;
                foreach ($savedAssessmentRows as $saRow) {
                    $aId = (int)$saRow['assessment_id'];
                    if (!isset($activeAssessments[$aId]) || $saRow['score'] === null) continue;
                    $meta = $activeAssessments[$aId];
                    if ($meta['max_score'] > 0) {
                        $assessmentWeighted += ((float)$saRow['score'] / $meta['max_score']) * $meta['weight'];
                    }
                    $hasAnyAssessment = true;
                }

                $score = $entry['score'] !== null ? (float)$entry['score'] : null;
                if ($score === null && !$hasAnyAssessment) {
                    $delete->execute([
                        'school_mode' => $mode,
                        'subject_teacher_id' => $assignment['id'],
                        'student_id' => $entry['student_id'],
                    ]);
                    continue;
                }

                $endTermWeighted = $score === null ? 0.0 : ($score / 100.0) * $endTermWeight;
                $totalScore = $endTermWeighted + $assessmentWeighted;
                [$grade, $remark] = $this->resolveGrade($totalScore, $rules);

                $upsert->execute([
                    'school_id' => $assignment['school_id'],
                    'school_mode' => $mode,
                    'subject_teacher_id' => $assignment['id'],
                    'academic_year_id' => $assignment['academic_year_id'],
                    'subject_id' => $assignment['subject_id'],
                    'staff_id' => $assignment['staff_id'],
                    'student_id' => $entry['student_id'],
                    'class_level' => $assignment['class_level'],
                    'score' => $score === null ? null : number_format($score, 2, '.', ''),
                    'grade' => $grade,
                    'remark' => $remark,
                    'entered_by_user_id' => $enteredByUserId,
                ]);
                $savedCount++;
            }

            $this->pdo->commit();
            return $savedCount;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    public function findMarkById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT id, school_id, staff_id FROM student_marks WHERE id = :id AND school_mode = :school_mode LIMIT 1'
        );
        $statement->execute(['id' => $id, 'school_mode' => SchoolMode::current()]);
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }
        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['staff_id'] = (int)$row['staff_id'];
        return $row;
    }

    public function deleteMark(int $id): bool
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'DELETE FROM student_marks WHERE id = :id AND school_mode = :school_mode'
        );
        $statement->execute(['id' => $id, 'school_mode' => SchoolMode::current()]);
        return $statement->rowCount() > 0;
    }

    private function resolveGrade(float $score, array $rules): array
    {
        $rounded = (int)round($score);
        foreach ($rules as $rule) {
            if ($rounded >= $rule['min_score'] && $rounded <= $rule['max_score']) {
                return [$rule['grade'], $rule['remark']];
            }
        }
        return ['', ''];
    }
}
