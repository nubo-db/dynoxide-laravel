<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures;

use Aws\DynamoDb\DynamoDbClient;

/**
 * An app's own subclass whose constructor takes more than the SDK's
 * settings, as one that adds tracing might.
 */
final class TracedDynamoDbClient extends DynamoDbClient
{
    /**
     * @param array<string, mixed> $args
     */
    public function __construct(array $args, public readonly object $tracer)
    {
        parent::__construct($args + ['service' => 'dynamodb']);
    }
}
