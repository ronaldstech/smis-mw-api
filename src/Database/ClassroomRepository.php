<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class ClassroomRepository
{
    private bool $tableEnsured = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureTable(): void
    {
        if ($this->tableEnsured) return;
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS classes (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                class_name VARCHAR(80) NOT NULL,
                school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
                section VARCHAR(20) NOT NULL DEFAULT '',
                academic_year SMALLINT UNSIGNED NOT NULL,
                school_id BIGINT UNSIGNED NOT NULL,
                teacher_id BIGINT UNSIGNED NULL,
                capacity SMALLINT UNSIGNED NOT NULL DEFAULT 30,
                status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_classes_mode_school_grade_section_year (school_mode, school_id, class_name, section, academic_year),
                INDEX idx_classes_school_status (school_id, status),
                INDEX idx_classes_teacher (teacher_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $modeCheck = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND COLUMN_NAME = 'school_mode'");
        if ((int)$modeCheck->fetchColumn() === 0) $this->pdo->exec("ALTER TABLE classes ADD COLUMN school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day' AFTER class_name");
        $oldIndex = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'uq_classes_school_grade_section_year'");
        if ((int)$oldIndex->fetchColumn() > 0) $this->pdo->exec('ALTER TABLE classes DROP INDEX uq_classes_school_grade_section_year');
        $newIndex = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'classes' AND INDEX_NAME = 'uq_classes_mode_school_grade_section_year'");
        if ((int)$newIndex->fetchColumn() === 0) $this->pdo->exec('ALTER TABLE classes ADD UNIQUE KEY uq_classes_mode_school_grade_section_year (school_mode, school_id, class_name, section, academic_year)');
        $this->tableEnsured = true;
    }

    public function all(?int $schoolId = null): array
    {
        $this->ensureTable();
        $sql =
            "SELECT c.id, c.class_name, c.section, c.academic_year, c.school_id,
                    COALESCE(s.name, '') AS school_name, c.teacher_id,
                    COALESCE(st.full_name, '') AS teacher_name, c.capacity, c.status,
                    c.created_at, c.updated_at
             FROM classes c
             LEFT JOIN schools s ON s.id = c.school_id
             LEFT JOIN staff st ON st.id = c.teacher_id
             WHERE c.school_mode = :school_mode " . ($schoolId === null ? '' : 'AND c.school_id = :school_id ') . 'ORDER BY c.academic_year DESC, s.name, c.class_name, c.section';
        $statement = $this->pdo->prepare($sql);
        $statement->execute($schoolId === null ? ['school_mode' => \Smis\SchoolMode::current()] : ['school_mode' => \Smis\SchoolMode::current(), 'school_id' => $schoolId]);
        return array_map([$this, 'formatRow'], $statement->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            "SELECT c.id, c.class_name, c.section, c.academic_year, c.school_id,
                    COALESCE(s.name, '') AS school_name, c.teacher_id,
                    COALESCE(st.full_name, '') AS teacher_name, c.capacity, c.status,
                    c.created_at, c.updated_at
             FROM classes c
             LEFT JOIN schools s ON s.id = c.school_id
             LEFT JOIN staff st ON st.id = c.teacher_id
             WHERE c.id = :id AND c.school_mode = :school_mode LIMIT 1"
        );
        $statement->execute(['id' => $id, 'school_mode' => \Smis\SchoolMode::current()]);
        $row = $statement->fetch();
        return $row === false ? null : $this->formatRow($row);
    }

    public function create(array $data): array
    {
        $this->ensureTable();
        $this->validateAssignments($data);
        $insert = $this->pdo->prepare(
            'INSERT INTO classes (class_name, school_mode, section, academic_year, school_id, teacher_id, capacity, status)
             VALUES (:class_name, :school_mode, :section, :academic_year, :school_id, :teacher_id, :capacity, :status)'
        );
        $insert->execute($data);
        return $this->findById((int)$this->pdo->lastInsertId()) ?? [];
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        if ($this->findById($id) === null) return null;
        $this->validateAssignments($data);
        $data['id'] = $id;
        $statement = $this->pdo->prepare(
            'UPDATE classes SET class_name = :class_name, section = :section,
                 academic_year = :academic_year, school_id = :school_id,
                 teacher_id = :teacher_id, capacity = :capacity, status = :status
             WHERE id = :id AND school_mode = :school_mode'
        );
        $statement->execute($data);
        return $this->findById($id);
    }

    public function delete(int $id): bool
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('DELETE FROM classes WHERE id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $id, 'school_mode' => \Smis\SchoolMode::current()]);
        return $statement->rowCount() > 0;
    }

    private function validateAssignments(array $data): void
    {
        $school = $this->pdo->prepare('SELECT id FROM schools WHERE id = :id LIMIT 1');
        $school->execute(['id' => $data['school_id']]);
        if ($school->fetchColumn() === false) throw new \InvalidArgumentException('Select a valid school.');

        $year = $this->pdo->prepare('SELECT id FROM academic_years WHERE school_id = :school_id AND academic_year = :academic_year AND school_mode = :school_mode LIMIT 1');
        $year->execute(['school_id' => $data['school_id'], 'academic_year' => $data['academic_year'], 'school_mode' => \Smis\SchoolMode::current()]);
        if ($year->fetchColumn() === false) {
            throw new \InvalidArgumentException('Select an academic year configured for the selected school in Settings.');
        }

        if ($data['teacher_id'] === null) return;
        $teacher = $this->pdo->prepare(
            "SELECT id FROM staff
             WHERE id = :id AND school_id = :school_id AND status = 'Active'
               AND role IN ('Teacher', 'Head Teacher', 'Deputy Head') LIMIT 1"
        );
        $teacher->execute(['id' => $data['teacher_id'], 'school_id' => $data['school_id']]);
        if ($teacher->fetchColumn() === false) {
            throw new \InvalidArgumentException('Choose an active teacher assigned to the selected school.');
        }
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['teacher_id'] = $row['teacher_id'] !== null ? (int)$row['teacher_id'] : null;
        $row['academic_year'] = (int)$row['academic_year'];
        $row['capacity'] = (int)$row['capacity'];
        return $row;
    }
}
