<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures;

use Aws\DynamoDb\DynamoDbClient;

/**
 * An app's own subclass of the SDK's client, as one that adds tracing or
 * helpers might be.
 */
final class AppDynamoDbClient extends DynamoDbClient
{
}
