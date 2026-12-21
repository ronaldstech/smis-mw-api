<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;
use RuntimeException;
use Throwable;

final class StudentRepository
{
    private bool $tableEnsured = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureTable(): void
    {
        if ($this->tableEnsured) return;

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS students (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                student_number VARCHAR(40) NOT NULL UNIQUE,
                school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
                full_name VARCHAR(120) NOT NULL,
                first_name VARCHAR(60) NOT NULL DEFAULT '',
                last_name VARCHAR(60) NOT NULL DEFAULT '',
                middle_name VARCHAR(60) NOT NULL DEFAULT '',
                gender ENUM('Female', 'Male', 'Other') NOT NULL,
                date_of_birth DATE NULL,
                grade VARCHAR(40) NOT NULL,
                school_id BIGINT UNSIGNED NOT NULL,
                guardian_name VARCHAR(120) NOT NULL DEFAULT '',
                guardian_phone VARCHAR(40) NOT NULL DEFAULT '',
                email VARCHAR(254) NOT NULL DEFAULT '',
                status ENUM('Active', 'Inactive', 'Graduated', 'Transferred') NOT NULL DEFAULT 'Active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_students_school_status (school_id, status),
                INDEX idx_students_name (full_name),
                INDEX idx_students_grade (grade)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $modeCheck = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = 'school_mode'");
        if ((int)$modeCheck->fetchColumn() === 0) {
            $this->pdo->exec("ALTER TABLE students ADD COLUMN school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day' AFTER student_number");
        }
        foreach (['first_name', 'last_name', 'middle_name'] as $nameColumn) {
            $check = $this->pdo->prepare(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students' AND COLUMN_NAME = :column_name"
            );
            $check->execute(['column_name' => $nameColumn]);
            if ((int)$check->fetchColumn() === 0) {
                $this->pdo->exec("ALTER TABLE students ADD COLUMN {$nameColumn} VARCHAR(60) NOT NULL DEFAULT '' AFTER full_name");
            }
        }
        $this->pdo->exec(
            "UPDATE students
             SET first_name = SUBSTRING_INDEX(TRIM(full_name), ' ', 1),
                 last_name = CASE WHEN LOCATE(' ', TRIM(full_name)) = 0 THEN '' ELSE SUBSTRING_INDEX(TRIM(full_name), ' ', -1) END,
                 middle_name = CASE
                     WHEN LOCATE(' ', TRIM(full_name)) = 0 THEN ''
                     ELSE TRIM(SUBSTRING(
                         TRIM(full_name),
                         CHAR_LENGTH(SUBSTRING_INDEX(TRIM(full_name), ' ', 1)) + 1,
                         GREATEST(0, CHAR_LENGTH(TRIM(full_name))
                             - CHAR_LENGTH(SUBSTRING_INDEX(TRIM(full_name), ' ', 1))
                             - CHAR_LENGTH(SUBSTRING_INDEX(TRIM(full_name), ' ', -1)))
                     ))
                 END
             WHERE first_name = '' AND TRIM(full_name) <> ''"
        );
        $this->tableEnsured = true;
    }

    public function all(?int $schoolId = null): array
    {
        $this->ensureTable();
        $sql =
            "SELECT st.id, st.student_number, st.full_name, st.first_name, st.last_name, st.middle_name,
                    st.gender, st.date_of_birth,
                    st.grade, st.school_id, COALESCE(sc.name, '') AS school_name,
                    st.guardian_name, st.guardian_phone, st.email, st.status,
                    st.created_at, st.updated_at
             FROM students st
             LEFT JOIN schools sc ON sc.id = st.school_id
             WHERE st.school_mode = :school_mode " . ($schoolId === null ? '' : 'AND st.school_id = :school_id ') . 'ORDER BY st.id DESC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute($schoolId === null ? ['school_mode' => \Smis\SchoolMode::current()] : ['school_mode' => \Smis\SchoolMode::current(), 'school_id' => $schoolId]);
        return array_map([$this, 'formatRow'], $statement->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            "SELECT st.id, st.student_number, st.full_name, st.first_name, st.last_name, st.middle_name,
                    st.gender, st.date_of_birth,
                    st.grade, st.school_id, COALESCE(sc.name, '') AS school_name,
                    st.guardian_name, st.guardian_phone, st.email, st.status,
                    st.created_at, st.updated_at
             FROM students st
             LEFT JOIN schools sc ON sc.id = st.school_id
             WHERE st.id = :id AND st.school_mode = :school_mode LIMIT 1"
        );
        $statement->execute(['id' => $id, 'school_mode' => \Smis\SchoolMode::current()]);
        $row = $statement->fetch();
        return $row === false ? null : $this->formatRow($row);
    }

    public function create(array $data): array
    {
        $this->ensureTable();
        $data['full_name'] = $this->fullName($data);
        $school = $this->schoolCode((int)$data['school_id']);
        $code = strtoupper(trim($school));
        if (preg_match('/^[A-Z0-9_-]{1,30}$/', $code) !== 1) {
            throw new \InvalidArgumentException('The selected school code cannot be used to generate a student number.');
        }
        $mode = ($data['school_mode'] ?? \Smis\SchoolMode::current()) === 'open' ? 'open' : 'day';
        $modeTag = $mode === 'open' ? 'OPEN' : 'DAY';
        $lockName = 'smis_student_' . $code . '_' . $modeTag;
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lock->execute(['lock_name' => $lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new RuntimeException('Unable to reserve a student number.');
        }

        try {
            $this->pdo->beginTransaction();
            $prefix = $code . '-' . $modeTag . '-';
            $prefixPattern = strtr($prefix, ['=' => '==', '_' => '=_', '%' => '=%']) . '%';
            $existing = $this->pdo->prepare("SELECT student_number FROM students WHERE student_number LIKE :prefix ESCAPE '='");
            $existing->execute(['prefix' => $prefixPattern]);
            $highest = 0;
            foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $number) {
                if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', (string)$number, $matches)) {
                    $highest = max($highest, (int)$matches[1]);
                }
            }
            $data['student_number'] = $prefix . str_pad((string)($highest + 1), 3, '0', STR_PAD_LEFT);
            if ($data['email'] === '') {
                $data['email'] = strtolower($data['student_number']) . '@smis-mw.com';
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO students
                (student_number, school_mode, full_name, first_name, last_name, middle_name, gender, date_of_birth, grade, school_id, guardian_name, guardian_phone, email, status)
                 VALUES (:student_number, :school_mode, :full_name, :first_name, :last_name, :middle_name, :gender, :date_of_birth, :grade, :school_id, :guardian_name, :guardian_phone, :email, :status)'
            );
            $insert->execute($this->writeValues($data));
            $id = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
            return $this->findById($id) ?? array_merge(['id' => $id, 'school_name' => ''], $data);
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        if ($this->findById($id) === null) return null;
        $data['full_name'] = $this->fullName($data);
        $this->schoolCode((int)$data['school_id']);
        $statement = $this->pdo->prepare(
            'UPDATE students SET full_name = :full_name, first_name = :first_name,
                 last_name = :last_name, middle_name = :middle_name, gender = :gender,
                 date_of_birth = :date_of_birth, grade = :grade, school_id = :school_id,
                 guardian_name = :guardian_name, guardian_phone = :guardian_phone,
                 email = :email, status = :status WHERE id = :id AND school_mode = :school_mode'
        );
        $values = $this->writeValues($data);
        unset($values['student_number']);
        $values['id'] = $id;
        $statement->execute($values);
        return $this->findById($id);
    }

    public function delete(int $id): bool
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('DELETE FROM students WHERE id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $id, 'school_mode' => \Smis\SchoolMode::current()]);
        return $statement->rowCount() > 0;
    }

    private function schoolCode(int $schoolId): string
    {
        $statement = $this->pdo->prepare('SELECT code FROM schools WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $schoolId]);
        $code = $statement->fetchColumn();
        if ($code === false) throw new \InvalidArgumentException('Select a valid school.');
        return (string)$code;
    }

    private function writeValues(array $data): array
    {
        return [
            'student_number' => $data['student_number'] ?? null,
            'school_mode' => $data['school_mode'],
            'full_name' => $data['full_name'],
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'middle_name' => $data['middle_name'],
            'gender' => $data['gender'],
            'date_of_birth' => $data['date_of_birth'] !== '' ? $data['date_of_birth'] : null,
            'grade' => $data['grade'],
            'school_id' => $data['school_id'],
            'guardian_name' => $data['guardian_name'],
            'guardian_phone' => $data['guardian_phone'],
            'email' => $data['email'],
            'status' => $data['status'],
        ];
    }

    private function formatRow(array $row): array
    {
        $row['full_name'] = $this->fullName($row);
        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['date_of_birth'] = $row['date_of_birth'] ?? '';
        return $row;
    }

    private function fullName(array $data): string
    {
        return trim(implode(' ', array_filter([
            trim((string)$data['first_name']),
            trim((string)$data['middle_name']),
            trim((string)$data['last_name']),
        ], static fn(string $part): bool => $part !== '')));
    }
}
