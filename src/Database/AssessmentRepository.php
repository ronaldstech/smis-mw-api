<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;
use Smis\SchoolMode;

final class AssessmentRepository
{
    private bool $tableEnsured = false;

    public function __construct(private readonly PDO $pdo) {}

    public function ensureTable(): void
    {
        if ($this->tableEnsured) return;
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS assessments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            school_id BIGINT UNSIGNED NOT NULL,
            school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
            name VARCHAR(80) NOT NULL,
            weight DECIMAL(5,2) NOT NULL,
            max_score DECIMAL(7,2) NOT NULL,
            status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_assessment_school_mode_name (school_id, school_mode, name),
            INDEX idx_assessment_school_mode_status (school_id, school_mode, status),
            CONSTRAINT fk_assessments_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
            CONSTRAINT chk_assessment_weight CHECK (weight > 0 AND weight <= 100),
            CONSTRAINT chk_assessment_max_score CHECK (max_score > 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $this->tableEnsured = true;
    }

    public function all(?int $schoolId, string $mode): array
    {
        $this->ensureTable();
        $sql = 'SELECT a.id, a.school_id, s.name AS school_name, a.name, a.weight, a.max_score, a.status
                FROM assessments a JOIN schools s ON s.id = a.school_id
                WHERE a.school_mode = :school_mode ' . ($schoolId === null ? '' : 'AND a.school_id = :school_id ') .
                'ORDER BY s.name, a.name';
        $statement = $this->pdo->prepare($sql);
        $params = ['school_mode' => $mode];
        if ($schoolId !== null) $params['school_id'] = $schoolId;
        $statement->execute($params);
        return array_map(self::cast(...), $statement->fetchAll());
    }

    public function totalWeight(int $schoolId, string $mode, ?int $exceptId = null): float
    {
        $this->ensureTable();
        $sql = 'SELECT COALESCE(SUM(weight), 0) FROM assessments WHERE school_id = :school_id AND school_mode = :school_mode AND status = \'Active\' ' . ($exceptId === null ? '' : 'AND id <> :except_id');
        $statement = $this->pdo->prepare($sql);
        $params = ['school_id' => $schoolId, 'school_mode' => $mode];
        if ($exceptId !== null) $params['except_id'] = $exceptId;
        $statement->execute($params);
        return (float)$statement->fetchColumn();
    }

    public function hasScores(int $assessmentId, string $mode): bool
    {
        $this->ensureTable();
        $table = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_assessment_marks'");
        if ((int)$table->fetchColumn() === 0) return false;
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM student_assessment_marks WHERE assessment_id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $assessmentId, 'school_mode' => $mode]);
        return (int)$statement->fetchColumn() > 0;
    }

    public function find(int $id, string $mode): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('SELECT id, school_id, name, weight, max_score, status FROM assessments WHERE id = :id AND school_mode = :school_mode LIMIT 1');
        $statement->execute(['id' => $id, 'school_mode' => $mode]);
        $row = $statement->fetch();
        return $row === false ? null : self::cast($row);
    }

    public function create(array $input, string $mode): array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('INSERT INTO assessments (school_id, school_mode, name, weight, max_score) VALUES (:school_id, :school_mode, :name, :weight, :max_score)');
        $statement->execute(['school_id' => $input['school_id'], 'school_mode' => $mode, 'name' => $input['name'], 'weight' => $input['weight'], 'max_score' => $input['max_score']]);
        return $this->find((int)$this->pdo->lastInsertId(), $mode) ?? [];
    }

    public function update(int $id, array $input, string $mode): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('UPDATE assessments SET school_id = :school_id, name = :name, weight = :weight, max_score = :max_score WHERE id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $id, 'school_id' => $input['school_id'], 'name' => $input['name'], 'weight' => $input['weight'], 'max_score' => $input['max_score'], 'school_mode' => $mode]);
        return $this->find($id, $mode);
    }

    public function delete(int $id, string $mode): bool
    {
        $this->ensureTable();
        if ($this->hasScores($id, $mode)) return false;
        $statement = $this->pdo->prepare('DELETE FROM assessments WHERE id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $id, 'school_mode' => $mode]);
        return $statement->rowCount() > 0;
    }

    private static function cast(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['weight'] = (float)$row['weight'];
        $row['max_score'] = (float)$row['max_score'];
        return $row;
    }
}
