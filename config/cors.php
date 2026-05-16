<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure your settings for cross-origin resource sharing
    | or "CORS". This determines what cross-origin operations may execute
    | in web browsers. You are free to adjust these settings as needed.
    |
    | To learn more: https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => ['http://localhost:3000', 'http://localhost:3001', 'http://192.168.31.92:3000', 'https://imm-play-front.vercel.app', 'https://imm-play-admin.vercel.app', 'https://www.questhub.digital', 'https://www.questhub.ro', 'https://www.questhub.es', 'https://www.questhub.it', 'https://rov-web-frontent.vercel.app', 'https://admin.realorvirtual.com', 'https://www.realorvirtual.com', 'https://www.realorvirtual.de', 'https://www.realorvirtual.fr', 'https://rov-qa.vercel.app'],

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['Content-Type', 'X-Requested-With', 'Authorization', 'Accept', 'Origin', 'X-Visitor-Id'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
