<?php
declare(strict_types=1);

$localConfigPath = __DIR__ . '/database.local.php';
$localConfig = is_file($localConfigPath) ? require $localConfigPath : [];
if (!is_array($localConfig)) {
    throw new RuntimeException('config/database.local.php must return an array.');
}

$localDatabasePassword = $localConfig['database_password'] ?? '';
if (!is_string($localDatabasePassword)) {
    throw new RuntimeException('The local database password must be a string.');
}

$databaseEnvironment = $localConfig['database_environment'] ?? 'production';
if (!is_string($databaseEnvironment) || !in_array($databaseEnvironment, ['development', 'production'], true)) {
    throw new RuntimeException('The local database environment must be development or production.');
}

$databaseDefaults = $databaseEnvironment === 'development'
    ? [
        'host' => 'localhost',
        'name' => 'smis_mw',
        'user' => 'root',
        'password' => '',
    ]
    : [
        'host' => 'localhost',
        'name' => 'ljughtze_smis_mw',
        'user' => 'ljughtze_smis_mw',
        'password' => $localDatabasePassword,
    ];

$databaseSetting = static function (string $name, string $default): string {
    $value = getenv($name);
    return $value === false || $value === '' ? $default : $value;
};

return [
    'database' => [
        'host' => $databaseSetting('SMIS_DB_HOST', $databaseDefaults['host']),
        'name' => $databaseSetting('SMIS_DB_NAME', $databaseDefaults['name']),
        'user' => $databaseSetting('SMIS_DB_USER', $databaseDefaults['user']),
        'password' => $databaseSetting('SMIS_DB_PASSWORD', $databaseDefaults['password']),
    ],
    'allowed_origins' => array_filter(array_map(
        'trim',
        explode(',', getenv('SMIS_ALLOWED_ORIGINS') ?: 'http://localhost:5173,http://127.0.0.1:5173,https://smis-mw.online,https://www.smis-mw.online')
    )),
];
