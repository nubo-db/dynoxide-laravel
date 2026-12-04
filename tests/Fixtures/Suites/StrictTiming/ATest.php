<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures\Suites\StrictTiming;

use Aws\DynamoDb\Exception\DynamoDbException;
use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureReport;
use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureTestCase;
use Illuminate\Support\Facades\Cache;

/**
 * Run with FIXTURE_STRICT_TIMING=1. A table Dynoxide has only just created
 * is then CREATING until it has been described, and refuses writes until
 * then.
 */
final class ATest extends FixtureTestCase
{
    public function test_the_apps_table_takes_a_write_in_the_first_test(): void
    {
        Cache::put('strict', 'written');
        FixtureReport::record('written', ['value' => Cache::get('strict')]);
    }

    public function test_and_in_the_next(): void
    {
        Cache::put('strict', 'again');
        FixtureReport::record('again', ['value' => Cache::get('strict')]);
    }

    /** A table the test makes for itself takes no write until it's described. */
    public function test_a_table_the_test_creates_is_refused_until_described(): void
    {
        $client = $this->rawClient();
        $client->createTable([
            'TableName' => 'made_here',
            'KeySchema' => [['AttributeName' => 'id', 'KeyType' => 'HASH']],
            'AttributeDefinitions' => [['AttributeName' => 'id', 'AttributeType' => 'S']],
            'BillingMode' => 'PAY_PER_REQUEST',
        ]);
        $item = ['TableName' => 'made_here', 'Item' => ['id' => ['S' => 'a']]];

        $refused = null;
        try {
            $client->putItem($item);
        } catch (DynamoDbException $e) {
            $refused = $e->getAwsErrorCode();
        }
        $described = $client->describeTable(['TableName' => 'made_here'])['Table']['TableStatus'];
        $client->waitUntil('TableExists', ['TableName' => 'made_here', '@waiter' => ['delay' => 0]]);
        $client->putItem($item);

        FixtureReport::record('made here', ['refused' => $refused, 'described' => $described]);
    }
}
