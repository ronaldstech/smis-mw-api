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
                role ENUM(\'Teacher\', \'Head Teacher\', \'Deputy Head\', \'Administrator\', \'System Administrator\', \'School Administrator\', \'Support Staff\') NOT NULL DEFAULT \'Teacher\',
                department VARCHAR(100) NOT NULL DEFAULT \'\',
                school_id BIGINT UNSIGNED NULL,
                email VARCHAR(254) NOT NULL DEFAULT \'\',
                phone VARCHAR(40) NOT NULL DEFAULT \'\',
                user_id BIGINT UNSIGNED NULL UNIQUE,
                status ENUM(\'Active\', \'On Leave\', \'Inactive\') NOT NULL DEFAULT \'Active\',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_staff_status_role (status, role),
                INDEX idx_staff_school (school_id),
                INDEX idx_staff_name (full_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $modeColumn = $this->pdo->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff' AND COLUMN_NAME = 'school_mode'");
        if ((int)$modeColumn->fetchColumn() > 0) $this->pdo->exec('ALTER TABLE staff DROP COLUMN school_mode');

        $roleType = $this->pdo->query(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff' AND COLUMN_NAME = 'role'"
        )->fetchColumn();
        if (is_string($roleType) && str_starts_with($roleType, 'enum(')
            && (!str_contains($roleType, 'System Administrator') || !str_contains($roleType, 'School Administrator'))
        ) {
            $this->pdo->exec(
                "ALTER TABLE staff MODIFY role ENUM('Teacher', 'Head Teacher', 'Deputy Head', 'Administrator', 'System Administrator', 'School Administrator', 'Support Staff') NOT NULL DEFAULT 'Teacher'"
            );
        }

        $userIdColumn = $this->pdo->query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff' AND COLUMN_NAME = 'user_id'"
        )->fetchColumn();
        if ((int)$userIdColumn === 0) {
            $this->pdo->exec('ALTER TABLE staff ADD COLUMN user_id BIGINT UNSIGNED NULL UNIQUE AFTER phone');
        }

        $this->pdo->exec(
            "UPDATE staff SET school_id = NULL, department = ''
             WHERE role = 'System Administrator' AND (school_id IS NOT NULL OR department <> '')"
        );
        $this->pdo->exec(
            "UPDATE staff
             SET email = LOWER(CONCAT(staff_number, '@smis-mw.com'))
             WHERE (email = '' OR LOWER(email) LIKE '%@staff.smis.local') AND staff_number <> ''"
        );
        $this->pdo->exec(
            "UPDATE IGNORE users u
             INNER JOIN staff s ON s.user_id = u.id
             SET u.email = LOWER(CONCAT(s.staff_number, '@smis-mw.com'))
             WHERE LOWER(u.email) LIKE '%@staff.smis.local' AND s.staff_number <> ''"
        );

        $this->tableEnsured = true;
    }

    public function all(?int $schoolId = null): array
    {
        $this->ensureTable();
        $sql =
            'SELECT st.id, st.staff_number, st.full_name, st.role, st.department, st.school_id,
                    COALESCE(sc.name, \'\') AS school_name,
                    st.email, st.phone, st.status, st.created_at, st.updated_at
             FROM staff st
             LEFT JOIN schools sc ON sc.id = st.school_id
             ' . ($schoolId === null ? '' : 'WHERE st.school_id = :school_id ') . 'ORDER BY st.id DESC';
        $statement = $this->pdo->prepare($sql);
        $statement->execute($schoolId === null ? [] : ['school_id' => $schoolId]);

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
        if ($data['role'] === 'System Administrator') {
            $data['school_id'] = null;
            $data['department'] = '';
        }
        if ($data['role'] === 'System Administrator') {
            $schoolCode = 'SYS-ADMIN';
        } else {
            $school = $this->pdo->prepare('SELECT code FROM schools WHERE id = :id LIMIT 1');
            $school->execute(['id' => $data['school_id']]);
            $schoolCode = $school->fetchColumn();
            if ($schoolCode === false) {
                throw new \InvalidArgumentException('The selected school does not exist.');
            }
            $schoolCode = strtoupper(trim((string)$schoolCode));
            if (preg_match('/^[A-Z0-9_-]{1,31}$/', $schoolCode) !== 1) {
                throw new \InvalidArgumentException('The selected school code cannot be used to generate a staff number.');
            }
        }
        $prefix = $schoolCode . '-';
        $lockName = 'smis_staff_' . $schoolCode;
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lock->execute(['lock_name' => $lockName]);
        if ((int)$lock->fetchColumn() !== 1) {
            throw new \RuntimeException('Unable to reserve a staff number.');
        }

        try {
            $this->pdo->beginTransaction();
            $identityCheck = $this->pdo->prepare(
                'SELECT COUNT(*) FROM staff
                 WHERE (:email_check <> \'\' AND LOWER(email) = :email_value)
                    OR (:phone_check <> \'\' AND phone = :phone_value)'
            );
            $identityCheck->execute([
                'email_check' => $data['email'],
                'email_value' => strtolower($data['email']),
                'phone_check' => $data['phone'],
                'phone_value' => $data['phone'],
            ]);
            if ((int)$identityCheck->fetchColumn() > 0) {
                throw new \InvalidArgumentException('That email address or phone number is already assigned to another staff member.');
            }

            $existing = $this->pdo->prepare('SELECT staff_number FROM staff WHERE staff_number LIKE :prefix');
            $existing->execute(['prefix' => $prefix . '%']);
            $highest = 0;
            foreach ($existing->fetchAll(PDO::FETCH_COLUMN) as $number) {
                if (preg_match('/^' . preg_quote($prefix, '/') . '(\\d+)$/', (string)$number, $matches)) {
                    $highest = max($highest, (int)$matches[1]);
                }
            }
            $data['staff_number'] = $prefix . str_pad((string)($highest + 1), 3, '0', STR_PAD_LEFT);
            if ($data['email'] === '') {
                $data['email'] = strtolower($data['staff_number']) . '@smis-mw.com';
            }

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
            $userEmail = $data['email'];
            $userRole = match ($data['role']) {
                'System Administrator' => 'system_admin',
                'School Administrator' => 'school_admin',
                'Administrator' => 'admin',
                default => 'teacher',
            };
            $createUser = $this->pdo->prepare(
                'INSERT INTO users (name, email, password_hash, role, is_active)
                 VALUES (:name, :email, :password_hash, :role, :is_active)'
            );
            $createUser->execute([
                'name' => $data['full_name'],
                'email' => $userEmail,
                'password_hash' => password_hash('1234', PASSWORD_DEFAULT),
                'role' => $userRole,
                'is_active' => $data['status'] === 'Inactive' ? 0 : 1,
            ]);
            $userId = (int)$this->pdo->lastInsertId();
            $linkUser = $this->pdo->prepare('UPDATE staff SET user_id = :user_id WHERE id = :id');
            $linkUser->execute(['user_id' => $userId, 'id' => $id]);

            $this->pdo->commit();
            return $this->findById($id) ?? array_merge(['id' => $id, 'school_name' => ''], $data);
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }
    }

    public function update(int $id, array $data): ?array
    {
        $this->ensureTable();
        if ($data['role'] === 'System Administrator') {
            $data['school_id'] = null;
            $data['department'] = '';
        }
        $existing = $this->findById($id);
        if ($existing === null) {
            return null;
        }
        $linkedUser = $this->pdo->prepare('SELECT user_id FROM staff WHERE id = :id');
        $linkedUser->execute(['id' => $id]);
        $linkedUserId = $linkedUser->fetchColumn();

        $this->pdo->beginTransaction();
        try {
            if ($data['email'] === '') {
                $data['email'] = strtolower($data['staff_number']) . '@smis-mw.com';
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

            if ($linkedUserId !== false && $linkedUserId !== null) {
                $userEmail = $data['email'];
                $userRole = match ($data['role']) {
                    'System Administrator' => 'system_admin',
                    'School Administrator' => 'school_admin',
                    'Administrator' => 'admin',
                    default => 'teacher',
                };
                $syncUser = $this->pdo->prepare(
                    'UPDATE users
                     SET name = :name, email = :email, role = :role, is_active = :is_active
                     WHERE id = :id'
                );
                $syncUser->execute([
                    'id' => $linkedUserId,
                    'name' => $data['full_name'],
                    'email' => $userEmail,
                    'role' => $userRole,
                    'is_active' => $data['status'] === 'Inactive' ? 0 : 1,
                ]);
            }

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
        $this->pdo->beginTransaction();
        try {
            $staff = $this->pdo->prepare('SELECT user_id FROM staff WHERE id = :id LIMIT 1');
            $staff->execute(['id' => $id]);
            $userId = $staff->fetchColumn();
            if ($userId === false) {
                $this->pdo->commit();
                return false;
            }
            if ($userId !== null) {
                $deactivate = $this->pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :id');
                $deactivate->execute(['id' => $userId]);
            }
            $statement = $this->pdo->prepare('DELETE FROM staff WHERE id = :id');
            $statement->execute(['id' => $id]);
            $this->pdo->commit();
            return $statement->rowCount() > 0;
        } catch (\Throwable $exception) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $exception;
        }
    }

    private function formatRow(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['school_id'] = $row['school_id'] !== null ? (int)$row['school_id'] : null;
        return $row;
    }
}
