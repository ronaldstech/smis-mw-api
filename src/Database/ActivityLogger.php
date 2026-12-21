<?php
declare(strict_types=1);

namespace Smis\Database;

final class ActivityLogger
{
    public static function record(string $eventType, array $record): void
    {
        try {
            $user = $_SESSION['user'] ?? [];
            $name = trim((string)($record['full_name'] ?? ''));
            $number = trim((string)($record['student_number'] ?? $record['staff_number'] ?? ''));
            $parts = array_filter([
                $name !== '' ? $name : null,
                $number !== '' ? $number : null,
                isset($record['id']) ? 'ID ' . (int)$record['id'] : null,
                isset($record['school_mode']) ? ucfirst((string)$record['school_mode']) . ' mode' : null,
                isset($record['role']) ? (string)$record['role'] : null,
                isset($record['school_id']) ? 'School ' . (int)$record['school_id'] : null,
                self::deviceLabel((string)($_SERVER['HTTP_USER_AGENT'] ?? '')),
            ]);
            $details = implode(' | ', $parts);
            $statement = Connection::get()->prepare(
                'INSERT INTO activity_logs (event_type, actor_identifier, details, event_time) VALUES (:event_type, :actor, :details, :event_time)'
            );
            $statement->execute([
                'event_type' => $eventType,
                'actor' => $user['email'] ?? null,
                'details' => $details !== '' ? $details : 'Record activity',
                'event_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $exception) {
            error_log('SMIS activity log write failed: ' . $exception->getMessage());
        }
    }

    private static function deviceLabel(string $userAgent): string
    {
        $browser = match (true) {
            preg_match('/Edg\/(\d+)/', $userAgent, $matches) === 1 => 'Edge ' . $matches[1],
            preg_match('/Chrome\/(\d+)/', $userAgent, $matches) === 1 => 'Chrome ' . $matches[1],
            preg_match('/Firefox\/(\d+)/', $userAgent, $matches) === 1 => 'Firefox ' . $matches[1],
            preg_match('/Version\/(\d+).*Safari/', $userAgent, $matches) === 1 => 'Safari ' . $matches[1],
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Android') => 'Android',
            str_contains($userAgent, 'iPhone'), str_contains($userAgent, 'iPad') => 'iOS',
            str_contains($userAgent, 'Mac OS') => 'macOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => 'Unknown device',
        };
        return $browser . ' / ' . $os;
    }
}
