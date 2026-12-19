<?php

use Illuminate\Support\Str;
use Pdo\Mysql;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'pgsql'),

    /*
    |--------------------------------------------------------------------------
    | Database Roles
    |--------------------------------------------------------------------------
    |
    | The three accounts the system runs with. None of them is a superuser:
    | the application only does DML, migrations own the schema and the audit
    | retention account is the only one allowed to delete audit rows.
    |
    */

    'roles' => [
        'aplicacion' => env('DB_ROLE_APP', 'lotto_app'),
        'migraciones' => env('DB_ROLE_MIGRATIONS', 'lotto_migraciones'),
        'retencion' => env('DB_ROLE_RETENCION', 'lotto_retencion'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        /*
        |----------------------------------------------------------------------
        | Audit retention connection
        |----------------------------------------------------------------------
        |
        | Dedicated credentials for `audit:archive`: it needs DELETE on
        | `audit_events`, which the application account must never have. It
        | defaults to the retention role so a fresh install never falls back
        | to the application account.
        |
        */

        'audit_retention' => [
            'driver' => env('DB_RETENTION_DRIVER', 'pgsql'),
            'url' => env('DB_RETENTION_URL', env('DB_URL')),
            'host' => env('DB_RETENTION_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_RETENTION_PORT', env('DB_PORT', '5432')),
            'database' => env('DB_RETENTION_DATABASE', env('DB_DATABASE', 'forge')),
            'username' => env('DB_RETENTION_USERNAME', env('DB_ROLE_RETENCION', 'lotto_retencion')),
            'password' => env('DB_RETENTION_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'search_path' => env('DB_SEARCH_PATH', 'public'),
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'server_options' => array_filter([
                'lock_timeout' => env('DB_RETENTION_LOCK_TIMEOUT', env('DB_LOCK_TIMEOUT', '50000')),
                'statement_timeout' => env('DB_RETENTION_STATEMENT_TIMEOUT', env('DB_STATEMENT_TIMEOUT', '60000')),
            ], static fn ($valor): bool => $valor !== null && $valor !== ''),
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            /*
             * PostgreSQL waits for a row lock forever by default; MySQL capped
             * that wait with innodb_lock_wait_timeout (50 s). These server
             * options restore a bounded wait and add a backstop for runaway
             * statements, so a stuck transaction fails instead of draining
             * workers and connections. statement_timeout must stay above
             * lock_timeout so the specific lock error is the one that surfaces.
             */
            'server_options' => array_filter([
                'lock_timeout' => env('DB_LOCK_TIMEOUT', '50000'),
                'statement_timeout' => env('DB_STATEMENT_TIMEOUT', '60000'),
            ], static fn ($valor): bool => $valor !== null && $valor !== ''),
        ],

        /*
        |----------------------------------------------------------------------
        | Migrations connection
        |----------------------------------------------------------------------
        |
        | Schema owner account: it is the only one allowed to create, alter and
        | drop objects. Used explicitly by `migrate --database=migraciones` so
        | the running application never needs DDL privileges.
        |
        */

        'migraciones' => [
            'driver' => 'pgsql',
            'url' => env('DB_MIGRATIONS_URL', env('DB_URL')),
            'host' => env('DB_MIGRATIONS_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_MIGRATIONS_PORT', env('DB_PORT', '5432')),
            'database' => env('DB_MIGRATIONS_DATABASE', env('DB_DATABASE', 'laravel')),
            'username' => env('DB_MIGRATIONS_USERNAME', env('DB_ROLE_MIGRATIONS', 'lotto_migraciones')),
            'password' => env('DB_MIGRATIONS_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
