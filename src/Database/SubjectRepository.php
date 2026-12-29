<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class SubjectRepository
{
    private bool $tableEnsured = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ensureTable(): void
    {
        if ($this->tableEnsured) return;

        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS subjects (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                subject_code VARCHAR(24) NOT NULL,
                subject_name VARCHAR(120) NOT NULL,
                department ENUM('Sciences', 'Humanities', 'Languages') NOT NULL,
                status ENUM('Active', 'Inactive') NOT NULL DEFAULT 'Active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_subjects_code (subject_code),
                INDEX idx_subjects_status (status),
                INDEX idx_subjects_name (subject_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        $this->tableEnsured = true;
    }

    public function all(): array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT id, subject_code, subject_name, department, status, created_at, updated_at
             FROM subjects ORDER BY subject_name, subject_code'
        );
        $statement->execute();
        return array_map([$this, 'formatRow'], $statement->fetchAll());
    }

    public function findById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT id, subject_code, subject_name, department, status, created_at, updated_at
             FROM subjects WHERE id = :id LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        return $row === false ? null : $this->formatRow($row);
    }

    public function create(array $data): array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'INSERT INTO subjects (subject_code, subject_name, department, status)
             VALUES (:subject_code, :subject_name, :department, :status)'
        );
        $statement->execute([
            'subject_code' => $data['subject_code'],
            'subject_name' => $data['subject_name'],
            'department' => $data['department'],
            'status' => $data['status'],
        ]);
        return $this->findById((int)$this->pdo->lastInsertId()) ?? [];
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'UPDATE subjects
             SET subject_code = :subject_code, subject_name = :subject_name,
                 department = :department, status = :status
             WHERE id = :id'
        );
        $statement->execute([
            'id' => $id,
            'subject_code' => $data['subject_code'],
            'subject_name' => $data['subject_name'],
            'department' => $data['department'],
            'status' => $data['status'],
        ]);
        return $this->findById($id);
    }

    public function delete(int $id): bool
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('DELETE FROM subjects WHERE id = :id');
        $statement->execute(['id' => $id]);
        return $statement->rowCount() > 0;
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        return $row;
    }
}
