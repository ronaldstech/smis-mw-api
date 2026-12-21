<?php
declare(strict_types=1);

namespace Smis\Database;

final class ActivityLogger
{
    private static bool $deviceColumnEnsured = false;

    public static function record(string $eventType, array $record): void
    {
        try {
            $user = $_SESSION['user'] ?? [];
            $pdo = Connection::get();
            self::ensureActivityColumns($pdo);
            $deviceInfo = (string)($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown device');
            $details = json_encode([
                'action' => $eventType,
                'record' => $record,
                'actor_name' => $user['name'] ?? null,
                'actor_role' => $user['role'] ?? null,
                'device_info' => substr($deviceInfo, 0, 1000),
                'ip_address' => substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $statement = $pdo->prepare(
                'INSERT INTO activity_logs (event_type, actor_identifier, details, device, event_time) VALUES (:event_type, :actor, :details, :device, :event_time)'
            );
            $statement->execute([
                'event_type' => $eventType,
                'actor' => $user['email'] ?? null,
                'details' => $details ?: '{}',
                'device' => self::deviceLabel($deviceInfo),
                'event_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $exception) {
            error_log('SMIS activity log write failed: ' . $exception->getMessage());
        }
    }

    public static function ensureActivityColumns(\PDO $pdo): void
    {
        if (self::$deviceColumnEnsured) return;
        foreach ([
            'device' => 'VARCHAR(255) NULL AFTER details',
            'status' => "VARCHAR(32) NOT NULL DEFAULT 'SUCCESS' AFTER event_time",
            'reason' => 'TEXT NULL AFTER status',
        ] as $column => $definition) {
            $check = $pdo->prepare(
                "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_logs' AND COLUMN_NAME = :column_name"
            );
            $check->execute(['column_name' => $column]);
            if ((int)$check->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE activity_logs ADD COLUMN {$column} {$definition}");
            }
        }
        self::$deviceColumnEnsured = true;
    }

    public static function deviceLabel(string $userAgent): string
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
