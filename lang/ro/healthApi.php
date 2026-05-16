<?php
return [
    'status' => 'ok',
    'app' => [
        'name' => 'Numele aplicației',
        'env' => 'Mediu',
        'url' => 'URL',
        'debug' => 'Mod debug',
        'timezone' => 'Fus orar',
        'laravel_version' => 'Versiune Laravel',
        'php_version' => 'Versiune PHP',
        'sapi' => 'API server',
    ],
    'server_datetime' => 'Data și ora serverului',
    'cache' => ['store' => 'Magazin cache'],
    'queue' => ['connection' => 'Conexiune', 'driver' => 'Driver'],
    'database' => ['connection' => 'Conexiune', 'driver' => 'Driver', 'status' => 'Status', 'error' => 'Eroare'],
    'redis' => ['connection' => 'Conexiune', 'status' => 'Status', 'error' => 'Eroare'],
    'request' => ['ip' => 'Adresă IP', 'user_agent' => 'User Agent'],
    'status_ok' => 'ok',
    'status_error' => 'eroare',
];
