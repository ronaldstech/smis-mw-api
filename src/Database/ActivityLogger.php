<?php
declare(strict_types=1);

namespace Smis\Database;

use PDOException;

final class ActivityLogger
{
    public static function record(string $eventType, array $record): void
    {
        try {
            $user = $_SESSION['user'] ?? [];
            $details = json_encode([
                'action' => $eventType,
                'record' => $record,
                'actor_name' => $user['name'] ?? null,
                'actor_role' => $user['role'] ?? null,
                'device_info' => substr((string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown device'), 0, 1000),
                'ip_address' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $statement = Connection::get()->prepare(
                'INSERT INTO activity_logs (event_type, actor_identifier, details, event_time) VALUES (:event_type, :actor, :details, :event_time)'
            );
            $statement->execute([
                'event_type' => $eventType,
                'actor' => $user['email'] ?? null,
                'details' => $details ?: '{}',
                'event_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $exception) {
            error_log('SMIS activity log write failed: ' . $exception->getMessage());
        }
    }
}
