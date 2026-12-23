<?php

use Illuminate\Support\Str;

/*
 * How the nightly backup (spatie/laravel-backup) dumps MySQL and MariaDB.
 * The dump runs in one consistent read, so it never locks the live tables.
 * It keeps the structure of every table but skips the rows of the Pulse and
 * Telescope monitoring tables: those rows are short-lived request metrics,
 * and they made up most of the uncompressed dump. After a restore these
 * tables are empty and fill again on their own.
 */
$monitoringTables = [
    'pulse_aggregates',
    'pulse_entries',
    'pulse_values',
    'telescope_entries',
    'telescope_entries_tags',
    'telescope_monitoring',
];

$backupDump = [
    'useSingleTransaction' => true,
    'exclude_tables_data'  => $monitoringTables,
];

/*
 * The same for PostgreSQL. pg_dump always reads one consistent snapshot. The
 * owner and the grants are left out, so the dump can be restored by any user.
 */
$backupDumpPostgres = [
    'add_extra_option' => implode(' ', [
        '--no-owner',
        '--no-privileges',
        ...array_map(fn (string $table): string => "--exclude-table-data={$table}", $monitoringTables),
    ]),
];

/*
 * The driver of the tenancy connections (central, tenant_template and tenant).
 * They follow the main database when it is PostgreSQL. Everywhere else they
 * stay on MariaDB unless DB_TENANCY_DRIVER says otherwise.
 */
$tenancyDriver = (string) env('DB_TENANCY_DRIVER') ?: (env('DB_CONNECTION') === 'pgsql' ? 'pgsql' : 'mariadb');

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

    'default' => env('DB_CONNECTION', 'sqlite'),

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
            'driver'                  => 'sqlite',
            'url'                     => env('DB_URL'),
            'database'                => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix'                  => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout'            => null,
            'journal_mode'            => null,
            'synchronous'             => null,
        ],

        /*
        |--------------------------------------------------------------------------
        | Multi-Tenancy Connections (v2.0.0)
        |--------------------------------------------------------------------------
        |
        | Central database stores tenants, users, teams, and global reference data.
        | Tenant template is used by stancl/tenancy to create per-tenant databases.
        |
        */

        'central' => [
            'driver'         => $tenancyDriver,
            'url'            => env('DB_URL'),
            'host'           => env('DB_HOST', '127.0.0.1'),
            'port'           => env('DB_PORT', $tenancyDriver === 'pgsql' ? '5432' : '3306'),
            'database'       => env('DB_DATABASE', 'finaegis'),
            'username'       => env('DB_USERNAME', 'root'),
            'password'       => env('DB_PASSWORD', ''),
            'unix_socket'    => env('DB_SOCKET', ''),
            'charset'        => env('DB_CHARSET', $tenancyDriver === 'pgsql' ? 'utf8' : 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'engine'         => null,
            'search_path'    => 'public',
            'sslmode'        => env('DB_SSLMODE', 'prefer'),
            'sslrootcert'    => env('DB_SSLROOTCERT'),
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'tenant_template' => [
            'driver'         => $tenancyDriver,
            'url'            => env('DB_URL'),
            'host'           => env('DB_HOST', '127.0.0.1'),
            'port'           => env('DB_PORT', $tenancyDriver === 'pgsql' ? '5432' : '3306'),
            'database'       => null, // Set dynamically by stancl/tenancy
            'username'       => env('DB_USERNAME', 'root'),
            'password'       => env('DB_PASSWORD', ''),
            'unix_socket'    => env('DB_SOCKET', ''),
            'charset'        => env('DB_CHARSET', $tenancyDriver === 'pgsql' ? 'utf8' : 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'engine'         => null,
            'search_path'    => 'public',
            'sslmode'        => env('DB_SSLMODE', 'prefer'),
            'sslrootcert'    => env('DB_SSLROOTCERT'),
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        /*
        |--------------------------------------------------------------------------
        | Tenant Connection Fallback
        |--------------------------------------------------------------------------
        |
        | This connection is used as a fallback when tenancy is not initialized.
        | stancl/tenancy will override this connection when a tenant is active.
        | For testing without tenancy, this mirrors the default connection.
        |
        | Note: This is a union config supporting both SQLite and MySQL. Each driver
        | uses only the fields relevant to it and ignores the others.
        |
        */
        'tenant' => [
            'driver'         => $tenancyDriver,
            'url'            => env('DB_URL'),
            'host'           => env('DB_HOST', '127.0.0.1'),
            'port'           => env('DB_PORT', $tenancyDriver === 'pgsql' ? '5432' : '3306'),
            'database'       => env('DB_DATABASE', 'finaegis'),
            'username'       => env('DB_USERNAME', 'root'),
            'password'       => env('DB_PASSWORD', ''),
            'unix_socket'    => env('DB_SOCKET', ''),
            'charset'        => env('DB_CHARSET', $tenancyDriver === 'pgsql' ? 'utf8' : 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'engine'         => null,
            'search_path'    => 'public',
            'sslmode'        => env('DB_SSLMODE', 'prefer'),
            'sslrootcert'    => env('DB_SSLROOTCERT'),
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mysql' => [
            'driver'         => 'mysql',
            'url'            => env('DB_URL'),
            'host'           => env('DB_HOST', '127.0.0.1'),
            'port'           => env('DB_PORT', '3306'),
            'database'       => env('DB_DATABASE', 'laravel'),
            'username'       => env('DB_USERNAME', 'root'),
            'password'       => env('DB_PASSWORD', ''),
            'unix_socket'    => env('DB_SOCKET', ''),
            'charset'        => env('DB_CHARSET', 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'engine'         => null,
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
            'dump' => $backupDump,
        ],

        'mariadb' => [
            'driver'         => 'mariadb',
            'url'            => env('DB_URL'),
            'host'           => env('DB_HOST', '127.0.0.1'),
            'port'           => env('DB_PORT', '3306'),
            'database'       => env('DB_DATABASE', 'laravel'),
            'username'       => env('DB_USERNAME', 'root'),
            'password'       => env('DB_PASSWORD', ''),
            'unix_socket'    => env('DB_SOCKET', ''),
            'charset'        => env('DB_CHARSET', 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'engine'         => null,
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
            'dump' => $backupDump,
        ],

        'pgsql' => [
            'driver'         => 'pgsql',
            'url'            => env('DB_URL'),
            'host'           => env('DB_HOST', '127.0.0.1'),
            'port'           => env('DB_PORT', '5432'),
            'database'       => env('DB_DATABASE', 'laravel'),
            'username'       => env('DB_USERNAME', 'root'),
            'password'       => env('DB_PASSWORD', ''),
            'charset'        => env('DB_CHARSET', 'utf8'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'search_path'    => 'public',
            'sslmode'        => env('DB_SSLMODE', 'prefer'),
            'sslrootcert'    => env('DB_SSLROOTCERT'),
            'dump'           => $backupDumpPostgres,
        ],

        'sqlsrv' => [
            'driver'         => 'sqlsrv',
            'url'            => env('DB_URL'),
            'host'           => env('DB_HOST', 'localhost'),
            'port'           => env('DB_PORT', '1433'),
            'database'       => env('DB_DATABASE', 'laravel'),
            'username'       => env('DB_USERNAME', 'root'),
            'password'       => env('DB_PASSWORD', ''),
            'charset'        => env('DB_CHARSET', 'utf8'),
            'prefix'         => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

        /*
        |----------------------------------------------------------------------
        | Regional Read Replicas (v3.5.0 — Multi-Region Data Residency)
        |----------------------------------------------------------------------
        |
        | Read-only replicas for region-local queries. Used by
        | DataResidencyService when cross-region read optimization is enabled.
        |
        */

        'replica-eu' => [
            'driver'         => 'mariadb',
            'host'           => env('DB_REPLICA_EU_HOST', '127.0.0.1'),
            'port'           => env('DB_REPLICA_EU_PORT', '3306'),
            'database'       => env('DB_REPLICA_EU_DATABASE', 'finaegis'),
            'username'       => env('DB_REPLICA_EU_USERNAME', 'root'),
            'password'       => env('DB_REPLICA_EU_PASSWORD', ''),
            'charset'        => env('DB_CHARSET', 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'replica-us' => [
            'driver'         => 'mariadb',
            'host'           => env('DB_REPLICA_US_HOST', '127.0.0.1'),
            'port'           => env('DB_REPLICA_US_PORT', '3306'),
            'database'       => env('DB_REPLICA_US_DATABASE', 'finaegis'),
            'username'       => env('DB_REPLICA_US_USERNAME', 'root'),
            'password'       => env('DB_REPLICA_US_PASSWORD', ''),
            'charset'        => env('DB_CHARSET', 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'replica-apac' => [
            'driver'         => 'mariadb',
            'host'           => env('DB_REPLICA_APAC_HOST', '127.0.0.1'),
            'port'           => env('DB_REPLICA_APAC_PORT', '3306'),
            'database'       => env('DB_REPLICA_APAC_DATABASE', 'finaegis'),
            'username'       => env('DB_REPLICA_APAC_USERNAME', 'root'),
            'password'       => env('DB_REPLICA_APAC_PASSWORD', ''),
            'charset'        => env('DB_CHARSET', 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'replica-uk' => [
            'driver'         => 'mariadb',
            'host'           => env('DB_REPLICA_UK_HOST', '127.0.0.1'),
            'port'           => env('DB_REPLICA_UK_PORT', '3306'),
            'database'       => env('DB_REPLICA_UK_DATABASE', 'finaegis'),
            'username'       => env('DB_REPLICA_UK_USERNAME', 'root'),
            'password'       => env('DB_REPLICA_UK_PASSWORD', ''),
            'charset'        => env('DB_CHARSET', 'utf8mb4'),
            'collation'      => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix'         => '',
            'prefix_indexes' => true,
            'strict'         => true,
            'options'        => extension_loaded('pdo_mysql') ? array_filter([
                Pdo\Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

    ],

    // Multi-connection test escape hatch. The UsesTenantConnection trait
    // checks this with === true, so only test base classes setting a
    // literal boolean override the testing-mode connection collapse.
    // Never bind to env() — env strings would not satisfy === true.
    'force_real_tenant_connection' => false,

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
        'table'                  => 'migrations',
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
            'prefix'  => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_') . '_database_'),
        ],

        'default' => [
            'url'      => env('REDIS_URL'),
            'host'     => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port'     => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url'      => env('REDIS_URL'),
            'host'     => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port'     => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
