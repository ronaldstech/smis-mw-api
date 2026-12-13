<?php
declare(strict_types=1);

namespace Smis\Http;

final class Cors
{
    public static function sendHeaders(): void
    {
        $config = require __DIR__ . '/../../config/config.php';
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

        if (in_array($origin, $config['allowed_origins'], true)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
            header('Vary: Origin');
        }

        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type, Accept');
    }
}
