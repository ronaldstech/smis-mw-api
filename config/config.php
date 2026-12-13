<?php
declare(strict_types=1);

return [
    'database' => [
        'host' => getenv('SMIS_DB_HOST') ?: '127.0.0.1',
        'name' => getenv('SMIS_DB_NAME') ?: 'smis_mw',
        'user' => getenv('SMIS_DB_USER') ?: 'root',
        'password' => getenv('SMIS_DB_PASSWORD') ?: '',
    ],
    'allowed_origins' => array_filter(array_map(
        'trim',
        explode(',', getenv('SMIS_ALLOWED_ORIGINS') ?: 'http://localhost:5173,http://127.0.0.1:5173')
    )),
];
