<?php
return [
    'status' => 'ok',
    'app' => [
        'name' => 'Anwendungsname',
        'env' => 'Umgebung',
        'url' => 'URL',
        'debug' => 'Debug-Modus',
        'timezone' => 'Zeitzone',
        'laravel_version' => 'Laravel-Version',
        'php_version' => 'PHP-Version',
        'sapi' => 'Server-API',
    ],
    'server_datetime' => 'Serverdatum und -zeit',
    'cache' => ['store' => 'Cache-Speicher'],
    'queue' => ['connection' => 'Verbindung', 'driver' => 'Treiber'],
    'database' => ['connection' => 'Verbindung', 'driver' => 'Treiber', 'status' => 'Status', 'error' => 'Fehler'],
    'redis' => ['connection' => 'Verbindung', 'status' => 'Status', 'error' => 'Fehler'],
    'request' => ['ip' => 'IP-Adresse', 'user_agent' => 'User-Agent'],
    'status_ok' => 'ok',
    'status_error' => 'Fehler',
];
