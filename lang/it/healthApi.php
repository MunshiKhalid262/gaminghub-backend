<?php
return [
    'status' => 'ok',
    'app' => [
        'name' => 'Nome dell\'applicazione',
        'env' => 'Ambiente',
        'url' => 'URL',
        'debug' => 'Modalità debug',
        'timezone' => 'Fuso orario',
        'laravel_version' => 'Versione Laravel',
        'php_version' => 'Versione PHP',
        'sapi' => 'API del server',
    ],
    'server_datetime' => 'Data e ora del server',
    'cache' => ['store' => 'Archivio cache'],
    'queue' => ['connection' => 'Connessione', 'driver' => 'Driver'],
    'database' => ['connection' => 'Connessione', 'driver' => 'Driver', 'status' => 'Stato', 'error' => 'Errore'],
    'redis' => ['connection' => 'Connessione', 'status' => 'Stato', 'error' => 'Errore'],
    'request' => ['ip' => 'Indirizzo IP', 'user_agent' => 'User Agent'],
    'status_ok' => 'ok',
    'status_error' => 'errore',
];
