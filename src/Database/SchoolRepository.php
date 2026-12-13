<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class SchoolRepository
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
            'CREATE TABLE IF NOT EXISTS schools (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(40) NOT NULL UNIQUE,
                name VARCHAR(160) NOT NULL,
                type ENUM(\'Primary\', \'Secondary\', \'Combined\') NOT NULL DEFAULT \'Secondary\',
                district VARCHAR(100) NOT NULL DEFAULT \'\',
                address VARCHAR(255) NOT NULL DEFAULT \'\',
                principal VARCHAR(120) NOT NULL DEFAULT \'\',
                email VARCHAR(254) NOT NULL DEFAULT \'\',
                phone VARCHAR(40) NOT NULL DEFAULT \'\',
                status ENUM(\'Active\', \'Inactive\') NOT NULL DEFAULT \'Active\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_schools_status_type (status, type),
                INDEX idx_schools_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $this->tableEnsured = true;
    }

    public function all(): array
    {
        $this->ensureTable();
        $statement = $this->pdo->query(
            'SELECT id, code, name, type, district, address, principal, email, phone, status, created_at, updated_at
             FROM schools
             ORDER BY id DESC'
        );

        $rows = $statement->fetchAll();
        return array_map([$this, 'formatRow'], $rows);
    }

    public function findById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT id, code, name, type, district, address, principal, email, phone, status, created_at, updated_at
             FROM schools
             WHERE id = :id
             LIMIT 1'
        );
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();

        return $row === false ? null : $this->formatRow($row);
    }

    public function create(array $data): array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'INSERT INTO schools (code, name, type, district, address, principal, email, phone, status)
             VALUES (:code, :name, :type, :district, :address, :principal, :email, :phone, :status)'
        );
        $statement->execute([
            'code' => $data['code'],
            'name' => $data['name'],
            'type' => $data['type'],
            'district' => $data['district'],
            'address' => $data['address'],
            'principal' => $data['principal'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'status' => $data['status'],
        ]);

        $id = (int)$this->pdo->lastInsertId();
        return $this->findById($id) ?? array_merge(['id' => $id], $data);
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        if ($this->findById($id) === null) {
            return null;
        }

        $statement = $this->pdo->prepare(
            'UPDATE schools
             SET code = :code,
                 name = :name,
                 type = :type,
                 district = :district,
                 address = :address,
                 principal = :principal,
                 email = :email,
                 phone = :phone,
                 status = :status
             WHERE id = :id'
        );
        $statement->execute([
            'id' => $id,
            'code' => $data['code'],
            'name' => $data['name'],
            'type' => $data['type'],
            'district' => $data['district'],
            'address' => $data['address'],
            'principal' => $data['principal'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'status' => $data['status'],
        ]);

        return $this->findById($id);
    }

    public function delete(int $id): bool
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('DELETE FROM schools WHERE id = :id');
        $statement->execute(['id' => $id]);

        return $statement->rowCount() > 0;
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        return $row;
    }
}
