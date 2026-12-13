<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class StaffRepository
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
            'CREATE TABLE IF NOT EXISTS staff (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                staff_number VARCHAR(40) NOT NULL UNIQUE,
                full_name VARCHAR(120) NOT NULL,
                role ENUM(\'Teacher\', \'Head Teacher\', \'Deputy Head\', \'Administrator\', \'Support Staff\') NOT NULL DEFAULT \'Teacher\',
                department VARCHAR(100) NOT NULL DEFAULT \'\',
                school_id BIGINT UNSIGNED NULL,
                email VARCHAR(254) NOT NULL DEFAULT \'\',
                phone VARCHAR(40) NOT NULL DEFAULT \'\',
                status ENUM(\'Active\', \'On Leave\', \'Inactive\') NOT NULL DEFAULT \'Active\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_staff_status_role (status, role),
                INDEX idx_staff_school (school_id),
                INDEX idx_staff_name (full_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $this->tableEnsured = true;
    }

    public function all(): array
    {
        $this->ensureTable();
        $statement = $this->pdo->query(
            'SELECT st.id, st.staff_number, st.full_name, st.role, st.department, st.school_id,
                    COALESCE(sc.name, \'\') AS school_name,
                    st.email, st.phone, st.status, st.created_at, st.updated_at
             FROM staff st
             LEFT JOIN schools sc ON sc.id = st.school_id
             ORDER BY st.id DESC'
        );

        $rows = $statement->fetchAll();
        return array_map([$this, 'formatRow'], $rows);
    }

    public function findById(int $id): ?array
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT st.id, st.staff_number, st.full_name, st.role, st.department, st.school_id,
                    COALESCE(sc.name, \'\') AS school_name,
                    st.email, st.phone, st.status, st.created_at, st.updated_at
             FROM staff st
             LEFT JOIN schools sc ON sc.id = st.school_id
             WHERE st.id = :id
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
            'INSERT INTO staff (staff_number, full_name, role, department, school_id, email, phone, status)
             VALUES (:staff_number, :full_name, :role, :department, :school_id, :email, :phone, :status)'
        );
        $statement->execute([
            'staff_number' => $data['staff_number'],
            'full_name' => $data['full_name'],
            'role' => $data['role'],
            'department' => $data['department'],
            'school_id' => $data['school_id'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'status' => $data['status'],
        ]);

        $id = (int)$this->pdo->lastInsertId();
        return $this->findById($id) ?? array_merge(['id' => $id, 'school_name' => ''], $data);
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        if ($this->findById($id) === null) {
            return null;
        }

        $statement = $this->pdo->prepare(
            'UPDATE staff
             SET staff_number = :staff_number,
                 full_name = :full_name,
                 role = :role,
                 department = :department,
                 school_id = :school_id,
                 email = :email,
                 phone = :phone,
                 status = :status
             WHERE id = :id'
        );
        $statement->execute([
            'id' => $id,
            'staff_number' => $data['staff_number'],
            'full_name' => $data['full_name'],
            'role' => $data['role'],
            'department' => $data['department'],
            'school_id' => $data['school_id'],
            'email' => $data['email'],
            'phone' => $data['phone'],
            'status' => $data['status'],
        ]);

        return $this->findById($id);
    }

    public function delete(int $id): bool
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('DELETE FROM staff WHERE id = :id');
        $statement->execute(['id' => $id]);

        return $statement->rowCount() > 0;
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['school_id'] = $row['school_id'] !== null ? (int)$row['school_id'] : null;
        return $row;
    }
}
