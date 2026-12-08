# Dynoxide for Laravel

Run Laravel's DynamoDB cache, locks, rate limiter, sessions and failed jobs,
and an app's own DynamoDB tables and clients, against
[Dynoxide](https://github.com/nubo-db/dynoxide), a DynamoDB-compatible
engine, in your tests and on your machine. It builds on the
[core PHP package](https://github.com/nubo-db/dynoxide-php), which downloads,
verifies and starts the Dynoxide binary, and adds the Laravel parts:

- a testing trait, `UsesDynoxide`, that starts Dynoxide once per test
  process, points the app's DynamoDB stores and its own DynamoDB clients at
  it, creates the tables your config and schema file name, and empties them
  after each test;
- `php artisan dynoxide:serve`, which runs Dynoxide on port 8800 for local
  development, with those tables already created.

It reads your app's own config, so custom table names, custom key attributes
and extra `dynamodb` stores need no extra setup. An app that keeps its own
records in DynamoDB declares those tables in a schema file
([below](#your-own-tables-and-clients)).

## Install

```sh
composer require --dev nubo-db/dynoxide-laravel
```

It needs PHP 8.2 or later and Laravel 12 or 13. It pulls in
`aws/aws-sdk-php`, which Laravel's DynamoDB drivers need but don't install.
Laravel discovers the service provider, so there's nothing to register.

The Dynoxide binary comes from the core package: it's downloaded and
checksum-verified on first use, or you can point `DYNOXIDE_BINARY` at one you
already have. The core package's README covers
[the download, the cache and your own binary](https://github.com/nubo-db/dynoxide-php#ci).

## Tests

Put the trait on your base `TestCase`:

```php
namespace Tests;

use Dynoxide\Laravel\Testing\UsesDynoxide;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use UsesDynoxide;
}
```

Every test needs the server, and the base class is where they all get it.
One server serves the whole PHP process, however many classes use the
trait. With Pest, `pest()->extend(Tests\TestCase::class)` in `tests/Pest.php`
brings it in, or `uses(UsesDynoxide::class)` in a single file.

On the base class, every test needs the Dynoxide binary, including tests
that never touch DynamoDB. On a CI runner with no network the first
download fails and so does the whole suite, unless `DYNOXIDE_BINARY` points
at a binary already on the machine.

The trait never changes which drivers your app uses. A stock `phpunit.xml`
sets the cache and sessions to `array`, so change those lines to use
DynamoDB, and add the failed-job one if you want failed jobs there too:

```xml
<env name="CACHE_STORE" value="dynamodb"/>
<env name="SESSION_DRIVER" value="dynamodb"/>
<env name="QUEUE_FAILED_DRIVER" value="dynamodb"/>
```

If nothing in the app uses DynamoDB (judged from `cache.default`,
`cache.limiter`, the session driver and store, the stores behind a failover
store among those, `queue.failed.driver`, the schema file and the DynamoDB
clients the app binds), the trait prints a notice
once per process naming these lines, so a suite that never touches
Dynoxide doesn't pass quietly.

DynamoDB has no way to empty a table in one call, so Laravel's
`DynamoDbStore::flush()` throws. With `CACHE_STORE=dynamodb`, any test that
calls `Cache::flush()` or runs `cache:clear` now fails. The trait's reset
after each test does that job instead, so those calls can go.

### What the trait does

Before the first test in a process creates its app, the trait starts
Dynoxide on a free port and exports its endpoint to the environment as
`DYNAMODB_ENDPOINT`, `AWS_ENDPOINT_URL_DYNAMODB` and
`AWS_ENDPOINT_URL_DYNAMODB_STREAMS`, with
`AWS_IGNORE_CONFIGURED_ENDPOINT_URLS=false` so a shared AWS config file
can't send the SDK to AWS instead. A stock config reads those as the app
boots.

Credentials and a region wait until the first app has booted, so that its
`.env` or `.env.testing` is in the environment by then. Laravel never
overwrites a variable that's already set, so exporting them any earlier
would replace the app's own. Then, once per process, the trait sets
`AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY` to dummy values, and empties
`AWS_SESSION_TOKEN`, only if no access key is set anywhere, and sets
`AWS_REGION` and `AWS_DEFAULT_REGION` only if neither is set. An empty
line such as `AWS_ACCESS_KEY_ID=`, as in Laravel's own `.env.example`,
counts as not set, and the dummy value then stays in place for every later
test rather than being blanked when the next app loads the file.

So credentials and a region your tests give S3 or SQS, against MinIO or
LocalStack say, stay as they are, wherever they come from: the shell,
`phpunit.xml`, `.env` or `.env.testing`. Shell credentials from aws-vault or
an SSO login are kept too, so a client your tests don't fake can still
reach AWS with them. The DynamoDB stores don't need any of these: the trait
sets their credentials in the config, below.

With the core PHPUnit extension running the server
([below](#with-the-core-phpunit-extension)), the trait exports nothing. The
extension's export applies instead, and that always sets the dummy
credentials and region.

Then, in every test, once the app has booted, it:

- sets `endpoint`, `key`, `secret` and `region` to the server's on every cache
  store whose driver is `dynamodb`, and on `queue.failed` when its driver is
  `dynamodb`, and clears `token`, so a generated `queue.failed` block, which
  has none of them, works;
- drops anything `boot()` already resolved with the old settings: those cache
  stores, their `Cache::memo()` copies, the default store, DynamoDB sessions
  and the failed-job provider;
- rebuilds the rate limiter on the repointed store when it uses a DynamoDB
  store, keeping the named limiters your providers registered with
  `RateLimiter::for()`;
- creates any table the config names that doesn't exist yet: one for each
  `dynamodb` cache store, keyed on its `attributes.key` (`key` by default),
  and `queue.failed.table`, keyed on `application` and `uuid`. Sessions use a
  cache store's table. A table a test deleted is created again before the
  next test.

A `dynamodb` store with no `table` is skipped unless the app uses it (as the
default store, the rate limiter's, the session store, or behind a failover
store that is one of those), so a store whose table only production names
doesn't fail the tests. One the app does use fails with an error naming its
config key.

If two stores, or a store and the failed-job config, name the same table with
different keys, the test fails with an error naming both config paths. If a
table that's already there (in a database file from an earlier run, say) has
a different key from the one the config asks for, the error names the table
and both keys.

After each test it deletes every item in those tables, so a cached value, a
rate-limiter hit or a `ShouldBeUnique` lock doesn't carry into the next test.
Laravel's `DynamoDbStore::flush()` throws, so there's no other way to clear
them. Tables a test creates for itself aren't touched.

To keep items from one test to the next, turn the reset off in the test case:

```php
protected function dynoxideResetsTables(): bool
{
    return false;
}
```

For a client of your own in a test, `$this->dynoxideServer()` returns the
running server:

```php
$client = new DynamoDbClient($this->dynoxideServer()->clientConfig());
```

### Your own tables and clients

An app that keeps its own records in DynamoDB, rather than only using
Laravel's drivers, usually binds a `DynamoDbClient` in a service provider and
writes to tables no Laravel config names. The trait handles both.

Declare the tables in a schema file and point `dynoxide.schema` at it, with
`DYNOXIDE_SCHEMA` in `phpunit.xml` or in a published `config/dynoxide.php`:

```xml
<env name="DYNOXIDE_SCHEMA" value="tests/dynamodb-tables.json"/>
```

A relative path is relative to the app's base path. The file holds one
`{"Table": ...}` object or a list of them, as `aws dynamodb describe-table`
prints them, so you can save a real table's description as it is. The trait
copies only what CreateTable takes: the key schema and attribute types,
global and local secondary indexes, the stream settings, the billing mode,
throughput and table class. Read-only fields such as `TableStatus`, ARNs and
counts are ignored. A file written by hand with CreateTable's own fields
inside `{"Table": ...}` works too, and a top-level `BillingMode` wins over
`BillingModeSummary`. Throughput with no billing mode means `PROVISIONED`,
as it does to CreateTable. With neither, the table is `PAY_PER_REQUEST`.

These tables are created, checked and emptied like the config's: created if
they aren't there, emptied after each test and at the start of a process, and
created again before the next test if a test deleted one. A table that's
already there (from a database file, or the core extension's `schema`) must
match the file on its key attributes and their types, and on each index's
name and key, or the test fails with an error naming both. Projections,
streams and billing may differ. New tables are waited for until they and
their global secondary indexes are `ACTIVE`. If a cache store or
`queue.failed` names a declared table, their keys must agree, and the
declared definition is used.

In each test the trait also points the app's own clients at the server. If
the container has `Aws\DynamoDb\DynamoDbClient`,
`Aws\DynamoDbStreams\DynamoDbStreamsClient` or `Aws\Sdk` bound (including
`aws`, the name `aws/aws-sdk-php-laravel` binds), it extends the binding so
the container hands out a client built from the server's settings. An
instance `boot()` already resolved is replaced too, and so is one a facade
fetched there. For `Aws\Sdk`, only the
`DynamoDb` and `DynamoDbStreams` sections change, so S3, SQS and the rest keep
their settings. An app's own subclass of `DynamoDbClient` is rebuilt as that
subclass, if its constructor takes the SDK's settings array alone; one that
needs more fails the test, so build it from `dynoxideServer()->clientConfig()`
and return `false` from `dynoxideReplacesClients()`. A subclass of `Aws\Sdk`
comes back as a plain `Aws\Sdk`. Nothing is bound that your app didn't bind, and test doubles (Mockery
mocks and PHPUnit mocks and stubs) are left alone.

Then any DynamoDB client the container builds, under whatever name, must
point at the server: one that points elsewhere fails the test, naming the
endpoint it has. A client resolved during the test fails before its first
call, and every time it's resolved after that. One the container already
holds when the test starts, from `boot()`, fails then, though any call `boot()`
made with it has already gone. That covers an endpoint hard-coded in
a provider, read from a variable with another name, or held in a cached
config that skips `env()`.

To keep the app's clients as it builds them, turn the replacement off:

```php
protected function dynoxideReplacesClients(): bool
{
    return false;
}
```

The check still runs, so a client that reads `DYNAMODB_ENDPOINT` passes and
one pointed somewhere else fails. It's off only when the reset is off too.

Some clients can't be reached:

- A singleton that took the client in `boot()`, such as a repository built
  with it, keeps the old one. Resolve the client when it's used rather than
  in the constructor, or rebind the singleton in your test's `setUp()`.
- A client built with `new DynamoDbClient(...)` outside the container, or
  inside another package, isn't replaced or checked. Build it from
  `$this->dynoxideServer()->clientConfig()` in tests.
- Arguments passed where the Sdk makes a client win over the Sdk's own, so
  `app('aws')->createDynamoDb(['endpoint' => ...])` keeps that endpoint.
- The replaced clients use the server's endpoint, credentials and region, and
  the trait's own timeouts (2 seconds to connect, 30 for an answer). The
  app's `http` and `retries` settings, and anything else in an `Aws\Sdk`'s
  `DynamoDb` section, aren't kept: the SDK gives no way to read them back.

### Options

`dynoxideOptions()` takes the options the core package's `Dynoxide::start()`
does. To keep the data in a file between runs:

```php
protected function dynoxideOptions(): array
{
    return ['dbPath' => dirname(__DIR__) . '/storage/framework/testing/dynoxide.db'];
}
```

It's called before the app exists, so Laravel's helpers such as
`storage_path()` don't work in it.

`port` fixes the port the server listens on, where something outside the
tests needs to know it in advance. To set it from outside the code, use an
environment variable that's there before the app boots, from the shell, CI or
an `<env>` in `phpunit.xml`, not `.env`: the first call comes before Laravel
loads `.env`, so the second would ask for a different port and fail. An
environment variable is a string, so cast it:
`['port' => (int) getenv('DYNOXIDE_TEST_PORT')]`. Without the cast the core
refuses it with "must be of type int, string given". If the port is
taken, the tests fail with a `StartException` that names it, whose previous
exception is the core's `PortInUseException`. Under
ParaTest, and in a test that runs in a separate process, a fixed port is
refused, since each of those processes starts a server of its own.

`strictTiming` makes tables and indexes pass through DynamoDB's `CREATING`,
`UPDATING` and `DELETING` states, so a test that uses a table before it's
ready fails as it would against DynamoDB. A state ends once the table has been
described, which an SDK waiter does. The trait waits for the tables it
creates, so they're `ACTIVE` when a test starts. It needs `nubo-db/dynoxide`
1.9.0 and Dynoxide 1.9.0 or later:

```php
protected function dynoxideOptions(): array
{
    return ['strictTiming' => true];
}
```

The server also turns it on when `DYNOXIDE_STRICT_TIMING` is set in the
environment the tests run in, such as an `<env>` in `phpunit.xml`, and
`'strictTiming' => false` doesn't turn it off.

A process runs one server, so every test case in it must return the same
options, or the second one fails with an error naming both classes. Put
`dynoxideOptions()` on the base `TestCase` too.

Unless the reset is off, the trait also empties the config's and the schema
file's tables at the start of a process, so items left in a database file by an earlier run don't
reach the first test.

### Reading the cache in `boot()`

The server is running before the first app boots, but the tables come from
the app's config, so the trait can only create them once that app exists. A
provider that reads or writes the DynamoDB cache in `boot()` therefore gets a
`ResourceNotFoundException` in the first test of each process (each ParaTest
worker is a process). From the second test on, the tables are there and it
works.

There are two ways round it: a `dbPath` whose file already holds the tables
from an earlier run, or the core PHPUnit extension with a `schema` file that
creates them before any test starts ([below](#with-the-core-phpunit-extension)).
Either way, a read in that first `boot()` happens before the trait has
emptied the tables, so it can see an earlier run's items.

In that first `boot()` the dummy credentials aren't in the environment yet
either, so a read there uses whatever credentials the run has. With none at
all it fails for that reason instead. Setting `AWS_ACCESS_KEY_ID` and
`AWS_SECRET_ACCESS_KEY` to any value in `phpunit.xml` gets past that, since
Dynoxide accepts any credentials.

A provider that only resolves a store in `boot()`, without calling DynamoDB,
is fine: the trait swaps it for a repointed one.

### Failed jobs resolved in `boot()`

Laravel's DynamoDB failed-job provider reads `queue.failed.region` with no
default, and the generated `queue.failed` block doesn't have one. The trait
sets it in each test, but only after the app has booted, so if a provider
resolves `queue.failer` in `boot()`, that test fails with
`Undefined array key "region"` before the trait runs, and the trait can't
fix it. Give the block a region in `config/queue.php`:

```php
'failed' => [
    'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
    'database' => env('DB_CONNECTION', 'sqlite'),
    'table' => 'failed_jobs',
    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
],
```

With a region there, the provider resolved in `boot()` is replaced with one
that reaches Dynoxide, like the cache stores are.

### ParaTest and separate processes

Under ParaTest, and so `php artisan test --parallel` and Pest's `--parallel`,
each worker is its own process, so it starts its own server and creates its
own tables, and workers never see each other's data. With `dbPath` set, each
worker gets its own file with the worker's number on the end:
`dynoxide.db-1`, `dynoxide.db-2` and so on. ParaTest's `--no-test-tokens`
takes those numbers away, so it's refused when `dbPath` is set.

A test marked `#[RunInSeparateProcess]` (or `@runInSeparateProcess` on
PHPUnit 11) runs in a new PHP process, which starts a server of its own for
that one test and creates the tables again, writing nothing to stderr.

### With the core PHPUnit extension

If `phpunit.xml` also loads the core package's extension, the trait uses the
server the extension started rather than starting one of its own:

```xml
<extensions>
    <bootstrap class="Dynoxide\PHPUnit\Extension">
        <parameter name="schema" value="tests/dynoxide-schema.json"/>
    </bootstrap>
</extensions>
```

It still repoints the app's stores and clients at that server, creates any
table the schema didn't, and empties the tables the config and
`dynoxide.schema` name after each test, including ones the extension's
schema created. A table only the extension's schema names isn't emptied, so
point `dynoxide.schema` at the same file to have the trait empty your own
tables. The extension's parameters decide the database
file and schema, so a test case that returns options from `dynoxideOptions()`
fails with an error saying they belong in `phpunit.xml`.

If the extension failed to start its server, the trait's tests fail with
that error. The trait doesn't start a second server, which would ignore the
extension's settings.

A test run in a separate process has no extension server, so it starts its
own, without the extension's schema.

## Local development

`php artisan dynoxide:serve` runs Dynoxide in the foreground with your app's
tables already created, including those `dynoxide.schema` declares:

```console
$ php artisan dynoxide:serve

   INFO  Dynoxide running on [http://127.0.0.1:8800].

  Press Ctrl+C to stop
```

It uses port 8800 so it stays out of the way of `php artisan serve` on 8000.
Point the app at it in `.env`:

```dotenv
DYNAMODB_ENDPOINT=http://127.0.0.1:8800
AWS_ACCESS_KEY_ID=dynoxide
AWS_SECRET_ACCESS_KEY=dynoxide
AWS_DEFAULT_REGION=us-east-1
CACHE_STORE=dynamodb
SESSION_DRIVER=dynamodb
```

Dynoxide accepts any credentials, but Laravel only sends them when both the
key and the secret are set, and otherwise goes looking for real ones.

The trait isn't involved here, so for failed jobs the `queue.failed` block in
`config/queue.php` needs the same settings the cache store has, then
`QUEUE_FAILED_DRIVER=dynamodb` in `.env`:

```php
'failed' => [
    'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
    'database' => env('DB_CONNECTION', 'sqlite'),
    'table' => 'failed_jobs',
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    'endpoint' => env('DYNAMODB_ENDPOINT'),
],
```

The data lives in memory and goes when the command stops. The options are:

| Option | What it does |
|---|---|
| `--port` | The port to listen on. Defaults to 8800, or `DYNOXIDE_PORT`. |
| `--host` | The address to bind to. Defaults to `127.0.0.1`, or `DYNOXIDE_HOST`. |
| `--db-path` | Keep the data in this file, so it survives a restart. Defaults to `DYNOXIDE_DB_PATH`. |
| `--timeout` | Seconds to wait for Dynoxide to be ready. Defaults to 10, or `DYNOXIDE_START_TIMEOUT`. |
| `--strict-timing` | Have tables and indexes pass through `CREATING`, `UPDATING` and `DELETING` as in DynamoDB, rather than being ready at once. Off unless `DYNOXIDE_STRICT_TIMING` is true. Needs Dynoxide 1.9.0 or later. |
| `--no-tables` | Start without creating the app's tables, the schema file's included. |

The first time Dynoxide 1.9.0 or later opens a `--db-path` file an older
version wrote, it upgrades the file before it's ready. That's usually over in
well under a second, but a file with millions of secondary index rows can take
a minute or more. Dynoxide prints a line when it starts an upgrade, and from
then the command waits for it however long it takes, rather than giving up at
the timeout. Raise `--timeout` if another process may hold the file: Dynoxide
waits up to 30 seconds for it before that line, and that wait counts.

With Dynoxide 1.8.0 or later, if the port is taken the command says so,
names the port, and exits with status 4, which is Dynoxide's own. Change the port with `DYNOXIDE_PORT` and
`DYNAMODB_ENDPOINT` together. If a
`dynamodb` store or `queue.failed` names an endpoint on another port, the
command warns and names the config key. To change the defaults in a config
file instead, publish it:

```sh
php artisan vendor:publish --tag=dynoxide-config
```

Ctrl+C or SIGTERM stops the server cleanly. With Dynoxide 1.7.0 or later the
server also stops if the artisan process is killed outright. An older binary
(through `DYNOXIDE_BINARY`, say) still works, but the command warns that it
keeps running after a kill. The command's signal tests run on Linux and macOS
only.

## Not for production

This is for tests and local development. Don't point a production app at
Dynoxide, and keep the package in `require-dev`.

## Licence

Dual-licensed under either of [MIT](LICENSE-MIT) or
[Apache 2.0](LICENSE-APACHE), at your option, the same as Dynoxide.
