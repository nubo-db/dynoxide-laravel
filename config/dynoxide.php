<?php

return [

    /*
    | The port `php artisan dynoxide:serve` listens on. 8800 keeps clear of
    | `php artisan serve` (8000) and Vite (5173). Point DYNAMODB_ENDPOINT at
    | the same port. The command checks the value, so a typo is an error
    | rather than another port.
    */
    'port' => env('DYNOXIDE_PORT', 8800),

    /*
    | The address `php artisan dynoxide:serve` binds to.
    */
    'host' => env('DYNOXIDE_HOST', '127.0.0.1'),

    /*
    | A database file for `php artisan dynoxide:serve`, so data survives a
    | restart. Leave it empty to keep everything in memory.
    */
    'db_path' => env('DYNOXIDE_DB_PATH'),

    /*
    | How many seconds `php artisan dynoxide:serve` waits for Dynoxide to be
    | ready. A first start after a download can take longer while the system
    | checks the new binary.
    */
    'start_timeout' => env('DYNOXIDE_START_TIMEOUT', 10),

    /*
    | Whether `php artisan dynoxide:serve` has tables and indexes pass through
    | DynamoDB's CREATING, UPDATING and DELETING states, as they do in
    | DynamoDB, rather than being ready at once. Needs Dynoxide 1.9.0 or later.
    */
    'strict_timing' => env('DYNOXIDE_STRICT_TIMING', false),

    /*
    | A schema file declaring the app's own DynamoDB tables: one {"Table": ...}
    | object or a list of them, as `aws dynamodb describe-table` prints them.
    | The test trait creates these tables, checks their keys and empties them
    | between tests, and `php artisan dynoxide:serve` creates them too. A
    | relative path is relative to the app's base path.
    */
    'schema' => env('DYNOXIDE_SCHEMA'),

];
