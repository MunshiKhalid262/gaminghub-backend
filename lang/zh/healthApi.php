<?php
return [
    'status' => 'ok',
    'app' => [
        'name' => '应用程序名称',
        'env' => '环境',
        'url' => 'URL',
        'debug' => '调试模式',
        'timezone' => '时区',
        'laravel_version' => 'Laravel 版本',
        'php_version' => 'PHP 版本',
        'sapi' => '服务器 API',
    ],
    'server_datetime' => '服务器日期和时间',
    'cache' => ['store' => '缓存存储'],
    'queue' => ['connection' => '连接', 'driver' => '驱动'],
    'database' => ['connection' => '连接', 'driver' => '驱动', 'status' => '状态', 'error' => '错误'],
    'redis' => ['connection' => '连接', 'status' => '状态', 'error' => '错误'],
    'request' => ['ip' => 'IP 地址', 'user_agent' => '用户代理'],
    'status_ok' => 'ok',
    'status_error' => '错误',
];
