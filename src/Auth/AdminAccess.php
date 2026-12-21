<?php
declare(strict_types=1);

namespace Smis\Auth;

use PDOException;
use Smis\Database\Connection;
use Smis\Http\Response;

final class AdminAccess
{
    /** Null means system-wide access; an integer limits access to one school. */
    public static function schoolScope(): ?int
    {
        $user = self::activeUser();
        $role = strtolower($user['role']);
        if (in_array($role, ['admin', 'system_admin'], true)) return null;
        if ($role === 'school_admin' && $user['school_id'] !== null) return (int)$user['school_id'];
        Response::json(403, ['message' => 'Administrator access required.']);
    }

    /** Returns ['role' => string, 'school_id' => ?int, 'staff_id' => ?int] for admins and teachers. */
    public static function staffContext(): array
    {
        $user = self::activeUser();
        $role = strtolower($user['role']);
        if (in_array($role, ['admin', 'system_admin'], true)) {
            return ['role' => $role, 'school_id' => null, 'staff_id' => null];
        }
        if ($role === 'school_admin' && $user['school_id'] !== null) {
            return ['role' => $role, 'school_id' => (int)$user['school_id'], 'staff_id' => $user['staff_id']];
        }
        if ($role === 'teacher' && $user['school_id'] !== null && $user['staff_id'] !== null) {
            return ['role' => $role, 'school_id' => (int)$user['school_id'], 'staff_id' => (int)$user['staff_id']];
        }
        Response::json(403, ['message' => 'Workspace access required.']);
    }

    public static function assertAssignmentAccess(array $assignment, array $context): void
    {
        if (in_array($context['role'], ['admin', 'system_admin'], true)) {
            return;
        }
        if ((int)$assignment['school_id'] !== $context['school_id']) {
            Response::json(403, ['message' => 'You can only access data for your assigned school.']);
        }
        if ($context['role'] === 'teacher' && (int)$assignment['staff_id'] !== $context['staff_id']) {
            Response::json(403, ['message' => 'You can only access marks for your assigned subjects.']);
        }
    }

    public static function requireSystemAdmin(): void
    {
        $user = self::activeUser();
        $role = strtolower($user['role']);
        if (!in_array($role, ['admin', 'system_admin'], true)) {
            Response::json(403, ['message' => 'System administrator access required.']);
        }
    }

    public static function assertSchool(int $schoolId, ?int $schoolScope): void
    {
        if ($schoolScope !== null && $schoolId !== $schoolScope) {
            Response::json(403, ['message' => 'You can only access data for your assigned school.']);
        }
    }

    private static function activeUser(): array
    {
        if (!isset($_SESSION['user'])) Response::json(401, ['message' => 'Please sign in.']);
        $userId = filter_var($_SESSION['user']['id'] ?? null, FILTER_VALIDATE_INT);
        if ($userId === false || $userId <= 0) Response::json(401, ['message' => 'Please sign in again.']);

        try {
            $pdo = Connection::get();
            $statement = $pdo->prepare(
                'SELECT u.name, u.email, u.role, u.is_active, st.id AS staff_id, st.role AS staff_role, st.school_id
                 FROM users u
                 LEFT JOIN staff st ON st.user_id = u.id
                      OR (st.user_id IS NULL AND (
                          (CHAR_LENGTH(st.email) > 0 AND LOWER(st.email) = LOWER(u.email))
                          OR LOWER(CONCAT(st.staff_number, \'@smis-mw.com\')) = LOWER(u.email)
                          OR LOWER(CONCAT(st.staff_number, \'@staff.smis.local\')) = LOWER(u.email)
                      ))
                 WHERE u.id = :id LIMIT 1'
            );
            $statement->execute(['id' => $userId]);
            $user = $statement->fetch();
        } catch (PDOException $exception) {
            error_log('SMIS administrator authorization lookup failed: ' . $exception->getMessage());
            Response::json(503, ['message' => 'Administrator access is temporarily unavailable.']);
        }

        if ($user === false || !(bool)$user['is_active']) {
            Response::json(401, ['message' => 'Your account is inactive. Please sign in again or contact an administrator.']);
        }
        $role = match ($user['staff_role'] ?? '') {
            'System Administrator' => 'system_admin',
            'School Administrator' => 'school_admin',
            default => $user['role'],
        };
        $schoolId = $user['school_id'] !== null ? (int)$user['school_id'] : null;
        $staffId = $user['staff_id'] !== null ? (int)$user['staff_id'] : null;
        $_SESSION['user']['name'] = $user['name'];
        $_SESSION['user']['email'] = $user['email'];
        $_SESSION['user']['role'] = $role;
        $_SESSION['user']['school_id'] = $schoolId;
        return ['role' => $role, 'school_id' => $schoolId, 'staff_id' => $staffId];
    }
}
