<?php
declare(strict_types=1);

namespace Smis\Database;

use PDO;

final class UserRepository
{
    public function __construct(private readonly PDO $connection)
    {
    }

    public function findActiveByIdentifier(string $identifier): ?array
    {
        $statement = $this->connection->prepare(
            'SELECT u.id, u.name, u.email, u.password_hash, u.role
             FROM users u
             LEFT JOIN staff s ON s.user_id = u.id
             WHERE u.is_active = 1
               AND (LOWER(u.email) = :email OR s.staff_number = :staff_number
                    OR s.phone = :phone OR LOWER(s.email) = :staff_email)
             LIMIT 2'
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
}
