<?php

return [

    // Default frontend (fallback)
    'default' => 'https://realorvirtual.com',

    // Language-specific domains
    'domains' => [
        'localhost'        => 'http://localhost:3000',
        '127.0.0.1'        => 'http://localhost:3000',
        'realorvirtual.es'      => 'https://realorvirtual.es',
        'realorvirtual.it'      => 'https://realorvirtual.it',
        'realorvirtual.ro'      => 'https://realorvirtual.ro',
        'realorvirtual.com' => 'https://realorvirtual.com',
        'rov-qa.vercel.app' => 'https://rov-qa.vercel.app',
        'www.realorvirtual.de' => 'https://www.realorvirtual.de',
        'realorvirtual.de' => 'https://www.realorvirtual.de',
        'www.realorvirtual.fr' => 'https://www.realorvirtual.fr',
        'realorvirtual.fr' => 'https://www.realorvirtual.fr',
    ],

    // Optional: List of allowed domains for frontend override (for security)
    'whitelist_domains' => ['www.realorvirtual.com', 'realorvirtual.com', 'localhost', 'localhost:3000', 'www.realorvirtual.de', 'realorvirtual.de', 'www.realorvirtual.fr', 'realorvirtual.fr', 'rov-qa.vercel.app', 'realorvirtual.es', 'realorvirtual.it', 'realorvirtual.ro'],
];
