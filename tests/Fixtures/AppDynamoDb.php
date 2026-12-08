<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures;

use Aws\DynamoDb\DynamoDbClient;
use Illuminate\Support\Facades\Facade;

/**
 * An app's own facade for its DynamoDB client.
 *
 * @method static \Psr\Http\Message\UriInterface getEndpoint()
 */
final class AppDynamoDb extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return DynamoDbClient::class;
    }
}
