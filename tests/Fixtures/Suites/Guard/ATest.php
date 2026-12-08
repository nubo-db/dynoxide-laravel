<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures\Suites\Guard;

use Aws\DynamoDb\DynamoDbClient;
use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureReport;
use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureTestCase;

/**
 * The app resolves a DynamoDbClient of its own as it boots.
 */
final class ATest extends FixtureTestCase
{
    public function test_uses_the_apps_client(): void
    {
        $abstract = getenv('FIXTURE_BIND_CLIENT') === 'elsewhere' ? 'dynamo' : DynamoDbClient::class;
        FixtureReport::record('ran', ['endpoint' => (string) $this->app->make($abstract)->getEndpoint()]);
    }
}
