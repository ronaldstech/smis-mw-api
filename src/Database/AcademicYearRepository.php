<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class AcademicYearRepository
{
    private bool $tableEnsured = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureTable(): void
    {
        if ($this->tableEnsured) return;
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS academic_years (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                school_id BIGINT UNSIGNED NOT NULL,
                school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day',
                academic_year SMALLINT UNSIGNED NOT NULL,
                year_label VARCHAR(24) NOT NULL,
                start_date DATE NOT NULL,
                end_date DATE NOT NULL,
                status ENUM('Planned', 'Active', 'Completed') NOT NULL DEFAULT 'Planned',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_academic_year_mode_school_year (school_mode, school_id, academic_year),
                INDEX idx_academic_year_school_status (school_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $modeCheck = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'academic_years' AND COLUMN_NAME = 'school_mode'");
        if ((int)$modeCheck->fetchColumn() === 0) $this->pdo->exec("ALTER TABLE academic_years ADD COLUMN school_mode ENUM('day', 'open') NOT NULL DEFAULT 'day' AFTER school_id");
        $oldIndex = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'academic_years' AND INDEX_NAME = 'uq_academic_year_school_year'");
        if ((int)$oldIndex->fetchColumn() > 0) $this->pdo->exec('ALTER TABLE academic_years DROP INDEX uq_academic_year_school_year');
        $newIndex = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'academic_years' AND INDEX_NAME = 'uq_academic_year_mode_school_year'");
        if ((int)$newIndex->fetchColumn() === 0) $this->pdo->exec('ALTER TABLE academic_years ADD UNIQUE KEY uq_academic_year_mode_school_year (school_mode, school_id, academic_year)');
        $this->tableEnsured = true;
    }

    public function all(?int $schoolId = null): array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT ay.id, ay.school_id, ay.academic_year, ay.year_label, ay.start_date, ay.end_date,
                    ay.status, s.name AS school_name, ay.created_at, ay.updated_at
             FROM academic_years ay JOIN schools s ON s.id = ay.school_id ' .
            'WHERE ay.school_mode = :school_mode ' . ($schoolId === null ? '' : 'AND ay.school_id = :school_id ') .
            'ORDER BY ay.academic_year DESC, s.name'
        );
        $statement->execute($schoolId === null ? ['school_mode' => \Smis\SchoolMode::current()] : ['school_mode' => \Smis\SchoolMode::current(), 'school_id' => $schoolId]);
        return array_map([$this, 'formatRow'], $statement->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT ay.id, ay.school_id, ay.academic_year, ay.year_label, ay.start_date, ay.end_date,
                    ay.status, s.name AS school_name, ay.created_at, ay.updated_at
             FROM academic_years ay JOIN schools s ON s.id = ay.school_id WHERE ay.id = :id AND ay.school_mode = :school_mode LIMIT 1'
        );
        $statement->execute(['id' => $id, 'school_mode' => \Smis\SchoolMode::current()]);
        $row = $statement->fetch();
        return $row === false ? null : $this->formatRow($row);
    }

    public function schoolExists(int $schoolId): bool
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM schools WHERE id = :id');
        $statement->execute(['id' => $schoolId]);
        return (int)$statement->fetchColumn() > 0;
    }

    public function create(array $data): array
    {
        $this->ensureTable();
        $this->pdo->beginTransaction();
        try {
            $this->activateOnlyRequested($data);
            $statement = $this->pdo->prepare(
                'INSERT INTO academic_years (school_id, school_mode, academic_year, year_label, start_date, end_date, status)
                 VALUES (:school_id, :school_mode, :academic_year, :year_label, :start_date, :end_date, :status)'
            );
            $statement->execute($data);
            $id = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
            return $this->findById($id) ?? [];
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        $existing = $this->findById($id);
        if ($existing === null) return null;
        if ($existing['school_id'] !== $data['school_id'] || $existing['academic_year'] !== $data['academic_year']) {
            $classes = $this->pdo->prepare('SELECT COUNT(*) FROM classes WHERE school_id = :school_id AND academic_year = :academic_year AND school_mode = :school_mode');
            $classes->execute(['school_id' => $existing['school_id'], 'academic_year' => $existing['academic_year'], 'school_mode' => \Smis\SchoolMode::current()]);
            if ((int)$classes->fetchColumn() > 0) {
                throw new \DomainException('This academic year is assigned to classes, so its year and school cannot be changed.');
            }
        }
        $this->pdo->beginTransaction();
        try {
            $this->activateOnlyRequested($data, $id);
            $data['id'] = $id;
            $statement = $this->pdo->prepare(
                'UPDATE academic_years SET school_id = :school_id, academic_year = :academic_year,
                 year_label = :year_label, start_date = :start_date, end_date = :end_date, status = :status
                 WHERE id = :id AND school_mode = :school_mode'
            );
            $statement->execute($data);
            $this->pdo->commit();
            return $this->findById($id);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    public function delete(int $id): bool
    {
        $this->ensureTable();
        $year = $this->findById($id);
        if ($year === null) return false;
        $classes = $this->pdo->prepare('SELECT COUNT(*) FROM classes WHERE school_id = :school_id AND academic_year = :academic_year AND school_mode = :school_mode');
        $classes->execute(['school_id' => $year['school_id'], 'academic_year' => $year['academic_year'], 'school_mode' => \Smis\SchoolMode::current()]);
        if ((int)$classes->fetchColumn() > 0) {
            throw new \DomainException('This academic year is assigned to classes and cannot be deleted.');
        }
        $statement = $this->pdo->prepare('DELETE FROM academic_years WHERE id = :id AND school_mode = :school_mode');
        $statement->execute(['id' => $id, 'school_mode' => \Smis\SchoolMode::current()]);
        return $statement->rowCount() > 0;
    }

    private function activateOnlyRequested(array $data, ?int $exceptId = null): void
    {
        if ($data['status'] !== 'Active') return;
        $statement = $this->pdo->prepare(
            'UPDATE academic_years SET status = \'Planned\' WHERE school_id = :school_id AND school_mode = :school_mode AND status = \'Active\'' .
            ($exceptId === null ? '' : ' AND id <> :except_id')
        );
        $params = ['school_id' => $data['school_id'], 'school_mode' => $data['school_mode']];
        if ($exceptId !== null) $params['except_id'] = $exceptId;
        $statement->execute($params);
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['school_id'] = (int)$row['school_id'];
        $row['academic_year'] = (int)$row['academic_year'];
        return $row;
    }
}
