<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class UserRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function updateProfile(int $id, string $name, string $email, string $phone): void
    {
        $statement = $this->connection->prepare('UPDATE users SET name = :name, email = :email, phone = :phone WHERE id = :id AND is_active = 1');
        $statement->execute(['name' => $name, 'email' => $email, 'phone' => $phone, 'id' => $id]);
        $staff = $this->connection->prepare('UPDATE staff SET full_name = :name, email = :email, phone = :phone WHERE user_id = :id');
        $staff->execute(['name' => $name, 'email' => $email, 'phone' => $phone, 'id' => $id]);
    }

    public function updatePassword(int $id, string $passwordHash): void
    {
        $statement = $this->connection->prepare('UPDATE users SET password_hash = :password_hash WHERE id = :id AND is_active = 1');
        $statement->execute(['password_hash' => $passwordHash, 'id' => $id]);
        if ($statement->rowCount() !== 1) throw new \RuntimeException('Active account was not updated.');
    }
    public function ensurePhoneColumn(): void
    {
        $check = $this->connection->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'phone'"
        );
        $check->execute();
        if ((int)$check->fetchColumn() === 0) {
            $this->connection->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(40) NOT NULL DEFAULT '' AFTER email");
        }
    }
    public function ensureRoleValues(): void
    {
        $roleType = $this->connection->query(
            "SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'"
        )->fetchColumn();
        if (is_string($roleType) && str_starts_with($roleType, 'enum(')
            && (!str_contains($roleType, 'system_admin') || !str_contains($roleType, 'school_admin'))
        ) {
            $this->connection->exec(
                "ALTER TABLE users MODIFY role ENUM('admin', 'system_admin', 'school_admin', 'teacher', 'student', 'parent') NOT NULL DEFAULT 'student'"
            );
        }
    }

    public function findActiveByIdentifier(string $identifier): ?array
    {
        $statement = $this->connection->prepare(
            "SELECT u.id, u.name, u.email, u.password_hash, s.staff_number,
                    COALESCE(NULLIF(u.phone, ''), s.phone, '') AS phone,
                    CASE WHEN s.role = 'System Administrator' THEN 'system_admin'
                         WHEN s.role = 'School Administrator' THEN 'school_admin'
                         ELSE u.role END AS role,
                    s.school_id
             FROM users u
             LEFT JOIN staff s ON s.user_id = u.id
                  OR (s.user_id IS NULL AND (
                      (s.email <> '' AND LOWER(s.email) = LOWER(u.email))
                      OR LOWER(CONCAT(s.staff_number, '@smis-mw.com')) = LOWER(u.email)
                      OR LOWER(CONCAT(s.staff_number, '@staff.smis.local')) = LOWER(u.email)
                  ))
             WHERE u.is_active = 1
               AND (LOWER(u.email) = :email OR s.staff_number = :staff_number
                    OR s.phone = :phone OR LOWER(s.email) = :staff_email)
             LIMIT 2"
        );
        $statement->execute([
            'email' => strtolower($identifier),
            'staff_number' => strtoupper($identifier),
            'phone' => $identifier,
            'staff_email' => strtolower($identifier),
        ]);
        $matches = $statement->fetchAll();

        return count($matches) === 1 ? $matches[0] : null;
    }

    public function findActiveById(int $id): ?array
    {
        $statement = $this->connection->prepare(
            "SELECT u.id, u.name, u.email, u.password_hash, s.staff_number,
                    COALESCE(NULLIF(u.phone, ''), s.phone, '') AS phone,
                    CASE WHEN s.role = 'System Administrator' THEN 'system_admin'
                         WHEN s.role = 'School Administrator' THEN 'school_admin'
                         ELSE u.role END AS role,
                    s.school_id
             FROM users u
             LEFT JOIN staff s ON s.user_id = u.id
                  OR (s.user_id IS NULL AND (
                      (s.email <> '' AND LOWER(s.email) = LOWER(u.email))
                      OR LOWER(CONCAT(s.staff_number, '@smis-mw.com')) = LOWER(u.email)
                      OR LOWER(CONCAT(s.staff_number, '@staff.smis.local')) = LOWER(u.email)
                  ))
             WHERE u.id = :id AND u.is_active = 1 LIMIT 1"
        );
        $statement->execute(['id' => $id]);
        $user = $statement->fetch();
        return $user === false ? null : $user;
    }
}
