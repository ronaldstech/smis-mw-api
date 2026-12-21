<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;
use Smis\SchoolMode;

final class SubjectTeacherRepository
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
            "CREATE TABLE IF NOT EXISTS subject_teachers (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                school_id BIGINT UNSIGNED NOT NULL,
                school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
                academic_year_id BIGINT UNSIGNED NOT NULL,
                subject_id BIGINT UNSIGNED NOT NULL,
                staff_id BIGINT UNSIGNED NOT NULL,
                class_level VARCHAR(40) NOT NULL DEFAULT 'Form 1',
                status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_subject_teachers_assignment (school_mode, school_id, academic_year_id, subject_id, staff_id, class_level),
                INDEX idx_subject_teachers_school_mode (school_mode, school_id, status),
                INDEX idx_subject_teachers_year (academic_year_id),
                INDEX idx_subject_teachers_staff (staff_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );

        $this->tableEnsured = true;
    }

    public function all(?int $schoolId = null, ?int $staffId = null): array
    {
        $this->ensureTable();
        $mode = SchoolMode::current();
        $conditions = ['st.school_mode = :school_mode'];
        $params = ['school_mode' => $mode];
        if ($schoolId !== null) {
            $conditions[] = 'st.school_id = :school_id';
            $params['school_id'] = $schoolId;
        }
        if ($staffId !== null) {
            $conditions[] = 'st.staff_id = :staff_id';
            $params['staff_id'] = $staffId;
        }

        $sql =
            "SELECT st.id, st.school_id, COALESCE(sc.name, '') AS school_name,
                    st.school_mode, st.academic_year_id,
                    COALESCE(ay.year_label, '') AS year_label,
                    1 AS term,
                    st.subject_id,
                    COALESCE(sub.subject_code, '') AS subject_code,
                    COALESCE(sub.subject_name, '') AS subject_name,
                    st.staff_id,
                    COALESCE(sf.staff_number, '') AS staff_number,
                    COALESCE(sf.full_name, '') AS staff_name,
                    COALESCE(sf.role, '') AS staff_role,
                    st.class_level, st.status, st.created_at, st.updated_at
             FROM subject_teachers st
             LEFT JOIN schools sc ON sc.id = st.school_id
             LEFT JOIN academic_years ay ON ay.id = st.academic_year_id
             LEFT JOIN subjects sub ON sub.id = st.subject_id
             LEFT JOIN staff sf ON sf.id = st.staff_id
             WHERE " . implode(' AND ', $conditions) . '
             ORDER BY st.id DESC';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return array_map([$this, 'formatRow'], $statement->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            "SELECT st.id, st.school_id, COALESCE(sc.name, '') AS school_name,
                    st.school_mode, st.academic_year_id,
                    COALESCE(ay.year_label, '') AS year_label,
                    1 AS term,
                    st.subject_id,
                    COALESCE(sub.subject_code, '') AS subject_code,
                    COALESCE(sub.subject_name, '') AS subject_name,
                    st.staff_id,
                    COALESCE(sf.staff_number, '') AS staff_number,
                    COALESCE(sf.full_name, '') AS staff_name,
                    COALESCE(sf.role, '') AS staff_role,
                    st.class_level, st.status, st.created_at, st.updated_at
             FROM subject_teachers st
             LEFT JOIN schools sc ON sc.id = st.school_id
             LEFT JOIN academic_years ay ON ay.id = st.academic_year_id
             LEFT JOIN subjects sub ON sub.id = st.subject_id
             LEFT JOIN staff sf ON sf.id = st.staff_id
             WHERE st.id = :id AND st.school_mode = :school_mode
             LIMIT 1"
        );
        $statement->execute(['id' => $id, 'school_mode' => SchoolMode::current()]);
        $row = $statement->fetch();

        return $row === false ? null : $this->formatRow($row);
    }

    public function create(array $data): array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'INSERT INTO subject_teachers (school_id, school_mode, academic_year_id, subject_id, staff_id, class_level, status)
             VALUES (:school_id, :school_mode, :academic_year_id, :subject_id, :staff_id, :class_level, :status)'
        );
        $statement->execute([
            'school_id' => $data['school_id'],
            'school_mode' => $data['school_mode'],
            'academic_year_id' => $data['academic_year_id'],
            'subject_id' => $data['subject_id'],
            'staff_id' => $data['staff_id'],
            'class_level' => $data['class_level'],
            'status' => $data['status'],
        ]);

        return $this->findById((int)$this->pdo->lastInsertId()) ?? [];
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'UPDATE subject_teachers
             SET school_id = :school_id,
                 academic_year_id = :academic_year_id,
                 subject_id = :subject_id,
                 staff_id = :staff_id,
                 class_level = :class_level,
                 status = :status
             WHERE id = :id AND school_mode = :school_mode'
        );
        $statement->execute([
            'id' => $id,
            'school_mode' => $data['school_mode'],
            'school_id' => $data['school_id'],
            'academic_year_id' => $data['academic_year_id'],
            'subject_id' => $data['subject_id'],
            'staff_id' => $data['staff_id'],
            'class_level' => $data['class_level'],
            'status' => $data['status'],
        ]);

        return $this->findById($id);
    }

    public function delete(int $id): bool
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('DELETE FROM subject_teachers WHERE id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $id, 'school_mode' => SchoolMode::current()]);

        return $statement->rowCount() > 0;
    }

    public function schoolExists(int $schoolId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM schools WHERE id = :id');
        $statement->execute(['id' => $schoolId]);
        return (int)$statement->fetchColumn() > 0;
    }

    public function academicYearBelongsToSchool(int $academicYearId, int $schoolId, string $mode): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM academic_years WHERE id = :id AND school_id = :school_id AND school_mode = :school_mode'
        );
        $statement->execute(['id' => $academicYearId, 'school_id' => $schoolId, 'school_mode' => $mode]);
        return (int)$statement->fetchColumn() > 0;
    }

    public function subjectExistsInMode(int $subjectId, string $mode): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM subjects WHERE id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $subjectId, 'school_mode' => $mode]);
        return (int)$statement->fetchColumn() > 0;
    }

    public function staffBelongsToSchool(int $staffId, int $schoolId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM staff WHERE id = :id AND school_id = :school_id');
        $statement->execute(['id' => $staffId, 'school_id' => $schoolId]);
        return (int)$statement->fetchColumn() > 0;
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['academic_year_id'] = (int)$row['academic_year_id'];
        $row['term'] = (int)$row['term'];
        $row['subject_id'] = (int)$row['subject_id'];
        $row['staff_id'] = (int)$row['staff_id'];
        return $row;
    }
}
