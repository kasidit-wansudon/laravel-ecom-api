<?php

// Everything else comes from the defaults of the framework: php artisan config:publish database

return [

    'connections' => [

        // Several PHP processes write to one file: wait for each other instead of failing.
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 10000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'transaction_mode' => 'IMMEDIATE',
        ],

    ],

];
