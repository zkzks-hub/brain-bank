<?php

use Pdo\Mysql;

/*
| Two databases, each with its own user:
|   core   internal knowledge and the application tables (default)
|   public approved public facts only; the public advisor reads this one
| Every application table carries tenant_id (docs/TENANCY.md).
*/

$connection = fn (string $prefix) => [
    'driver' => env('DB_DRIVER', 'mysql'),
    'host' => env($prefix.'_HOST', 'localhost'),
    'port' => env($prefix.'_PORT', '3306'),
    'database' => env($prefix.'_DATABASE'),
    'username' => env($prefix.'_USERNAME'),
    'password' => env($prefix.'_PASSWORD', ''),
    'unix_socket' => env($prefix.'_SOCKET', ''),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
    'prefix' => '',
    'prefix_indexes' => true,
    'strict' => true,
    'engine' => 'InnoDB',
    'options' => extension_loaded('pdo_mysql') ? array_filter([
        Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
    ]) : [],
];

return [

    'default' => env('DB_CONNECTION', 'core'),

    'connections' => [
        'core' => $connection('DB_CORE'),
        'public' => $connection('DB_PUBLIC'),
    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [
        'client' => env('REDIS_CLIENT', 'phpredis'),
        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],
    ],

];
