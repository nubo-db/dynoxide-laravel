<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures\Suites;

use Aws\DynamoDb\DynamoDbClient;
use Dynoxide\Laravel\DynoxideServiceProvider;
use Dynoxide\Laravel\Testing\UsesDynoxide;
use Dynoxide\Laravel\Tests\Support\ReadsDynoxide;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase;

/**
 * The base for the fixture suites. The environment the driving test sets
 * chooses the options: FIXTURE_BINARY and FIXTURE_DB become the binary and
 * dbPath options, FIXTURE_STRICT_TIMING=1 the strictTiming option,
 * FIXTURE_KEY the cache table's key attribute, FIXTURE_LIMITER the store
 * the rate limiter uses, and FIXTURE_SCHEMA the schema file declaring the
 * app's own tables. FIXTURE_BIND_CLIENT=1 has the app bind a DynamoDbClient
 * of its own and resolve it as it boots, FIXTURE_BIND_CLIENT=nowhere one
 * with an endpoint where nothing listens, and FIXTURE_BIND_CLIENT=elsewhere
 * that one under a name the trait doesn't replace. FIXTURE_REPLACE=0 keeps the
 * app's clients as it builds them. FIXTURE_RESET=0 keeps items from one test to the next.
 * FIXTURE_ENV_DIR is where the app finds its .env files.
 */
abstract class FixtureTestCase extends TestCase
{
    use UsesDynoxide;
    use ReadsDynoxide;

    /**
     * @param Application $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [DynoxideServiceProvider::class];
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $key = getenv('FIXTURE_KEY');
        if ($key !== false && $key !== '') {
            $app['config']->set('cache.stores.dynamodb.attributes.key', $key);
        }
        $limiter = getenv('FIXTURE_LIMITER');
        if ($limiter !== false && $limiter !== '') {
            $app['config']->set('cache.limiter', $limiter);
        }
        $client = getenv('FIXTURE_BIND_CLIENT');
        if ($client === '1' || $client === 'nowhere' || $client === 'elsewhere') {
            $endpoint = $client === '1' ? [] : ['endpoint' => 'http://127.0.0.1:1'];
            $abstract = $client === 'elsewhere' ? 'dynamo' : DynamoDbClient::class;
            $app->singleton($abstract, static fn (): DynamoDbClient => new DynamoDbClient(['region' => 'us-east-1', 'version' => 'latest'] + $endpoint));
            $app->booted(static fn (Application $app): DynamoDbClient => $app->make($abstract));
        }
        $schema = getenv('FIXTURE_SCHEMA');
        if ($schema !== false && $schema !== '') {
            $app['config']->set('dynoxide.schema', $schema);
        }
    }

    protected function dynoxideReplacesClients(): bool
    {
        return getenv('FIXTURE_REPLACE') !== '0';
    }

    protected function dynoxideResetsTables(): bool
    {
        return getenv('FIXTURE_RESET') !== '0';
    }

    /**
     * FIXTURE_ENV_DIR gives the app a directory of its own for its .env
     * files, in place of the skeleton's.
     *
     * @param Application $app
     */
    protected function resolveApplicationEnvironmentVariables($app): void
    {
        $dir = getenv('FIXTURE_ENV_DIR');
        if ($dir !== false && $dir !== '') {
            $app->useEnvironmentPath($dir);
        }

        parent::resolveApplicationEnvironmentVariables($app);
    }

    /**
     * @return array<string, mixed>
     */
    protected function dynoxideOptions(): array
    {
        return array_filter([
            'binary' => getenv('FIXTURE_BINARY') ?: null,
            'dbPath' => getenv('FIXTURE_DB') ?: null,
            'strictTiming' => getenv('FIXTURE_STRICT_TIMING') === '1' ?: null,
        ]);
    }
}
