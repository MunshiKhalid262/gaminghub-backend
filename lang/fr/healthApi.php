<?php
return [
    'status' => 'ok',
    'app' => [
        'name' => 'Nom de l\'application',
        'env' => 'Environnement',
        'url' => 'URL',
        'debug' => 'Mode débogage',
        'timezone' => 'Fuseau horaire',
        'laravel_version' => 'Version Laravel',
        'php_version' => 'Version PHP',
        'sapi' => 'API serveur',
    ],
    'server_datetime' => 'Date et heure du serveur',
    'cache' => ['store' => 'Stockage du cache'],
    'queue' => ['connection' => 'Connexion', 'driver' => 'Pilote'],
    'database' => ['connection' => 'Connexion', 'driver' => 'Pilote', 'status' => 'Statut', 'error' => 'Erreur'],
    'redis' => ['connection' => 'Connexion', 'status' => 'Statut', 'error' => 'Erreur'],
    'request' => ['ip' => 'Adresse IP', 'user_agent' => 'Agent utilisateur'],
    'status_ok' => 'ok',
    'status_error' => 'erreur',
];
