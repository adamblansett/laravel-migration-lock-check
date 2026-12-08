<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Target Database Driver
    |--------------------------------------------------------------------------
    |
    | Controls driver-specific lock & index safety checks.
    | Supported values: "pgsql", "mysql".
    |
    */
    'driver' => env('MIGRATION_LOCK_CHECK_DRIVER', 'pgsql'),

    /*
    |--------------------------------------------------------------------------
    | Require Lock / Statement Timeout Guard (LMIG-003)
    |--------------------------------------------------------------------------
    |
    | When enabled, DDL migrations (Schema::table, DB::statement, etc.) must
    | configure a lock_timeout / statement_timeout / lock_wait_timeout guard.
    |
    */
    'require_lock_timeout' => env('MIGRATION_LOCK_CHECK_REQUIRE_LOCK_TIMEOUT', true),

    /*
    |--------------------------------------------------------------------------
    | Globally Ignored Rules
    |--------------------------------------------------------------------------
    |
    | List of rule IDs (e.g. ["LMIG-003", "LMIG-004"]) to suppress globally.
    | Individual statements can also be annotated with // @migration-lock-ignore.
    |
    */
    'ignored_rules' => [],
];
