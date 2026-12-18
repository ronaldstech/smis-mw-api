<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class GradingKeyRepository
{
    private bool $tableEnsured = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureTable(): void
    {
        if ($this->tableEnsured) return;
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS grading_keys (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                school_id BIGINT UNSIGNED NOT NULL,
                school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
                level ENUM('senior', 'junior') NOT NULL DEFAULT 'senior',
                grade VARCHAR(24) NOT NULL,
                min_score TINYINT UNSIGNED NOT NULL,
                max_score TINYINT UNSIGNED NOT NULL,
                remark VARCHAR(120) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_grading_keys_school_mode_level_grade (school_id, school_mode, level, grade),
                INDEX idx_grading_keys_mode_school (school_mode, school_id),
                CONSTRAINT fk_grading_keys_school FOREIGN KEY (school_id) REFERENCES schools (id) ON DELETE CASCADE,
                CONSTRAINT chk_grading_keys_score_range CHECK (min_score <= max_score)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $levelColumn = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grading_keys' AND COLUMN_NAME = 'level'");
        if ((int)$levelColumn->fetchColumn() === 0) {
            $this->pdo->exec("ALTER TABLE grading_keys ADD COLUMN level ENUM('senior', 'junior') NOT NULL DEFAULT 'senior' AFTER school_mode");
            $this->pdo->exec("UPDATE grading_keys SET level = 'junior' WHERE UPPER(grade) IN ('A', 'B', 'C', 'D', 'F')");
        }
        $newIndex = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grading_keys' AND INDEX_NAME = 'uq_grading_keys_school_mode_level_grade'");
        if ((int)$newIndex->fetchColumn() === 0) $this->pdo->exec('ALTER TABLE grading_keys ADD UNIQUE KEY uq_grading_keys_school_mode_level_grade (school_id, school_mode, level, grade)');
        $oldIndex = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grading_keys' AND INDEX_NAME = 'uq_grading_keys_school_mode_grade'");
        if ((int)$oldIndex->fetchColumn() > 0) $this->pdo->exec('ALTER TABLE grading_keys DROP INDEX uq_grading_keys_school_mode_grade');
        $this->tableEnsured = true;
    }

    public function all(?int $schoolId, string $mode): array
    {
        $this->ensureTable();
        $sql = 'SELECT g.id, g.school_id, s.name AS school_name, g.level, g.grade,
                       g.min_score, g.max_score, g.remark, g.created_at, g.updated_at
                FROM grading_keys g JOIN schools s ON s.id = g.school_id
                WHERE g.school_mode = :school_mode ' . ($schoolId === null ? '' : 'AND g.school_id = :school_id ') .
                'ORDER BY g.school_id, g.min_score, g.max_score, g.grade';
        $statement = $this->pdo->prepare($sql);
        $params = ['school_mode' => $mode];
        if ($schoolId !== null) $params['school_id'] = $schoolId;
        $statement->execute($params);
        return array_map([$this, 'formatRow'], $statement->fetchAll());
    }

    public function findById(int $id, string $mode, ?int $schoolScope = null): ?array
    {
        $this->ensureTable();
        $sql = 'SELECT g.id, g.school_id, s.name AS school_name, g.level, g.grade,
                       g.min_score, g.max_score, g.remark, g.created_at, g.updated_at
                FROM grading_keys g JOIN schools s ON s.id = g.school_id
                WHERE g.id = :id AND g.school_mode = :school_mode ' .
                ($schoolScope === null ? '' : 'AND g.school_id = :school_id ') . 'LIMIT 1';
        $statement = $this->pdo->prepare($sql);
        $params = ['id' => $id, 'school_mode' => $mode];
        if ($schoolScope !== null) $params['school_id'] = $schoolScope;
        $statement->execute($params);
        $row = $statement->fetch();
        return $row === false ? null : $this->formatRow($row);
    }

    public function schoolExists(int $schoolId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM schools WHERE id = :id');
        $statement->execute(['id' => $schoolId]);
        return (int)$statement->fetchColumn() > 0;
    }

    public function hasOverlappingRange(int $schoolId, string $mode, string $level, int $min, int $max, ?int $exceptId = null): bool
    {
        $sql = 'SELECT COUNT(*) FROM grading_keys
                WHERE school_id = :school_id AND school_mode = :school_mode AND level = :level
                  AND min_score <= :max_score AND max_score >= :min_score ' .
                ($exceptId === null ? '' : 'AND id <> :except_id');
        $statement = $this->pdo->prepare($sql);
        $params = ['school_id' => $schoolId, 'school_mode' => $mode, 'level' => $level, 'min_score' => $min, 'max_score' => $max];
        if ($exceptId !== null) $params['except_id'] = $exceptId;
        $statement->execute($params);
        return (int)$statement->fetchColumn() > 0;
    }

    public function create(array $data, string $mode): array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'INSERT INTO grading_keys (school_id, school_mode, level, grade, min_score, max_score, remark)
             VALUES (:school_id, :school_mode, :level, :grade, :min_score, :max_score, :remark)'
        );
        $statement->execute($data + ['school_mode' => $mode]);
        return $this->findById((int)$this->pdo->lastInsertId(), $mode) ?? [];
    }

    public function update(int $id, array $data, string $mode, ?int $schoolScope): ?array
    {
        $this->ensureTable();
        $scopeSql = $schoolScope === null ? '' : ' AND school_id = :school_scope';
        $statement = $this->pdo->prepare(
            'UPDATE grading_keys SET school_id = :school_id, level = :level, grade = :grade,
                 min_score = :min_score, max_score = :max_score, remark = :remark
             WHERE id = :id AND school_mode = :school_mode' . $scopeSql
        );
        $params = $data + ['id' => $id, 'school_mode' => $mode];
        if ($schoolScope !== null) $params['school_scope'] = $schoolScope;
        $statement->execute($params);
        return $this->findById($id, $mode, $schoolScope);
    }

    public function delete(int $id, string $mode, ?int $schoolScope): bool
    {
        $this->ensureTable();
        $scopeSql = $schoolScope === null ? '' : ' AND school_id = :school_id';
        $statement = $this->pdo->prepare('DELETE FROM grading_keys WHERE id = :id AND school_mode = :school_mode' . $scopeSql);
        $params = ['id' => $id, 'school_mode' => $mode];
        if ($schoolScope !== null) $params['school_id'] = $schoolScope;
        $statement->execute($params);
        return $statement->rowCount() > 0;
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['min_score'] = (int)$row['min_score'];
        $row['max_score'] = (int)$row['max_score'];
        return $row;
    }
}
