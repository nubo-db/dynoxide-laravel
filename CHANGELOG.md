# Changelog

## [Unreleased]

## [1.3.0] - 2026-12-08

Needs `nubo-db/dynoxide` 1.9.0.1 or later, which empties tables for the trait.

### Added

- **An app's own tables, from a schema file.** `dynoxide.schema` in
  `config/dynoxide.php` (`DYNOXIDE_SCHEMA`) names a file of `{"Table": ...}`
  objects, as `aws dynamodb describe-table` prints them, or with CreateTable's
  own fields inside. The trait creates those tables with their key types,
  indexes and stream settings, checks the keys of ones already there, and
  empties them between tests and at the start of a process.
  `dynoxide:serve` creates them too. An app whose only DynamoDB use is these
  tables no longer gets the notice saying nothing uses DynamoDB.
- **The app's own DynamoDB clients point at Dynoxide.** A bound
  `Aws\DynamoDb\DynamoDbClient`, `Aws\DynamoDbStreams\DynamoDbStreamsClient`
  or `Aws\Sdk` (including `aws`) is rebuilt from the server's settings in
  each test, and any DynamoDB client the container builds that points
  somewhere else fails the test, naming its endpoint.
  `dynoxideReplacesClients()` turns the rebuilding off.

### Changed

- **A table already there must match on key types and index keys.** The
  check on a table found already there, in a database file or made by the
  core extension's schema, now compares the key attributes' types and each
  index's name and key, as well as the key attribute names.
- **New tables are waited for until their indexes are `ACTIVE`,** as well as
  the table itself.
- **An app that binds its own DynamoDB client gets it pointed at Dynoxide.**
  A test that relied on such a client reaching another endpoint now reaches
  Dynoxide instead. Any other DynamoDB client or `Aws\Sdk` the container
  builds or holds, under a name the trait doesn't replace, must point at
  Dynoxide or the test fails. Returning `false` from `dynoxideReplacesClients()` keeps the app's
  client, but that check still runs unless `dynoxideResetsTables()` returns
  `false` too.
- **The core package empties the tables.** The reset calls
  `Server::emptyTables()` rather than scanning and deleting itself. A reset
  that fails, because the server stopped, didn't answer or refused a call,
  now throws the core's `TableResetException` rather than an AWS SDK
  exception.

## [1.2.1] - 2026-12-05

### Fixed

- **The test trait exports `AWS_ENDPOINT_URL_DYNAMODB_STREAMS` too.** The AWS
  SDK for PHP treats DynamoDB Streams as a separate service with its own
  variable, so a `DynamoDbStreamsClient` created with no endpoint went to AWS.
  This affected only a server the trait started. With the core package's
  PHPUnit extension, which already exports the variable, nothing changes.

## [1.2.0] - 2026-12-04

Needs `nubo-db/dynoxide` 1.9.0 or later, which runs Dynoxide 1.9.0.

### Added

- **`dynoxide:serve --strict-timing`**, and `strict_timing` in
  `config/dynoxide.php` (`DYNOXIDE_STRICT_TIMING` in `.env`), pass Dynoxide's
  `--strict-timing`, so tables and indexes pass through DynamoDB's
  `CREATING`, `UPDATING` and `DELETING` states rather than being ready at
  once. The command keeps `DYNOXIDE_STRICT_TIMING` out of the server's
  environment, so the setting it reads is the only one, and refuses a binary
  older than Dynoxide 1.9.0, which doesn't have the flag.
- **`strictTiming` in `dynoxideOptions()`** reaches the tests' server, with
  `nubo-db/dynoxide` 1.9.0, including on a ParaTest worker that gets a
  database file of its own. The trait describes each table it creates until
  it's `ACTIVE`, so a test can write to it at once.

### Changed

- **`dynoxide:serve` waits for a database upgrade past `--timeout`.** The
  first time Dynoxide 1.9.0 or later opens a `--db-path` file an older
  version wrote, it upgrades the file before it's ready, which on a large
  file can take a minute or more. From Dynoxide's line saying so, the command
  waits for the server to be ready or to exit, and shows that line straight
  away rather than once the server is ready.

## [1.1.0] - 2026-11-20

Needs `nubo-db/dynoxide` 1.8.0 or later, which runs Dynoxide 1.8.0.

### Behaviour changes

- **`dynoxide:serve` on a taken port exits 4**, not 1, with Dynoxide 1.8.0
  or later. It passes Dynoxide's own status through, and 1.8.0 exits 4 for a
  port that's in use. The message now names the port and how to change it.
  An older binary, through `DYNOXIDE_BINARY`, still exits 1 with the general
  message.

### Added

- **`port` in `dynoxideOptions()`** fixes the port the tests' server listens
  on. It's kept when ParaTest gives a worker its own database file, but a
  non-zero port under ParaTest or in a `#[RunInSeparateProcess]` test throws
  a `ConfigException`, since each of those processes starts a server of its
  own.

## [1.0.1] - 2026-11-17

### Fixed

- Needs `nubo-db/dynoxide` 1.7.0.1 or later. 1.7.0 writes to stderr on
  every start on Windows, which fails any test run in a separate process.

## [1.0.0] - 2026-11-17

The first release. It needs `nubo-db/dynoxide` 1.7.0 or
later, PHP 8.2 or later, and Laravel 12 or 13.

- The `UsesDynoxide` testing trait: one Dynoxide server per test process,
  the app's DynamoDB cache stores, rate limiter, sessions and failed jobs
  pointed at it, the tables the app's config names created, and those tables
  emptied after each test unless `dynoxideResetsTables()` returns false.
- `php artisan dynoxide:serve`, which runs Dynoxide on port 8800 with the
  app's tables for local development. `--timeout` sets how long it waits
  for Dynoxide to be ready.
- A publishable `config/dynoxide.php` for the command's port, host,
  database file and start timeout.
