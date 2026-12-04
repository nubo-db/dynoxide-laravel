<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests;

use Aws\CommandInterface;
use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Exception\DynamoDbException;
use Aws\MockHandler;
use Aws\Result;
use Dynoxide\Laravel\TableDefinitions;
use Dynoxide\Laravel\Testing\TableSet;
use Illuminate\Config\Repository;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * What TableSet asks DynamoDB for, against a client whose answers are set
 * here, so no server is involved.
 */
final class TableSetTest extends PHPUnitTestCase
{
    /** @var list<string> */
    private array $sent = [];

    public function test_a_set_up_lists_the_tables_and_creates_only_missing_ones(): void
    {
        $mock = new MockHandler();
        $tables = new TableSet($this->client($mock));

        // The first set-up knows no tables, so there's nothing to list.
        $mock->append(new Result([]), self::active());
        $tables->create(self::definitions());

        // The next: the table is listed, on the second page, so it isn't
        // created again.
        $mock->append(new Result(['TableNames' => ['another'], 'LastEvaluatedTableName' => 'another']));
        $mock->append(new Result(['TableNames' => ['cache']]));
        $tables->create(self::definitions());

        $this->assertSame(['CreateTable', 'DescribeTable', 'ListTables', 'ListTables'], $this->sent);
        $this->assertSame(['cache' => 1], $tables->created());
    }

    public function test_a_table_missing_from_the_listing_is_created_again(): void
    {
        $mock = new MockHandler();
        $tables = new TableSet($this->client($mock));
        $mock->append(new Result([]), self::active());
        $tables->create(self::definitions());

        // A test deleted it.
        $mock->append(new Result(['TableNames' => []]), new Result([]), self::active());
        $tables->create(self::definitions());

        $this->assertSame(['CreateTable', 'DescribeTable', 'ListTables', 'CreateTable', 'DescribeTable'], $this->sent);
        $this->assertSame(['cache' => 2], $tables->created());
    }

    /**
     * A server with strict timing holds a new table in CREATING until it has
     * been described, and refuses writes to it until then.
     */
    public function test_a_table_it_creates_is_described_until_it_is_active(): void
    {
        $mock = new MockHandler();
        $tables = new TableSet($this->client($mock));
        $mock->append(new Result([]), new Result(['Table' => ['TableStatus' => 'CREATING']]), self::active());

        $tables->create(self::definitions());

        $this->assertSame(['CreateTable', 'DescribeTable', 'DescribeTable'], $this->sent);
    }

    /**
     * A table that never leaves CREATING fails the set-up after ten seconds,
     * rather than hanging the run. It isn't counted as one of the set's
     * tables, so the next set-up finds it there and checks its key.
     */
    public function test_a_table_still_creating_after_ten_seconds_fails_the_set_up(): void
    {
        $mock = new MockHandler();
        $tables = new TableSet($this->client($mock));
        $creating = true;
        $answer = static function (CommandInterface $command) use (&$creating): Result|DynamoDbException {
            return match ($command->getName()) {
                'CreateTable' => $creating
                    ? new Result([])
                    : new DynamoDbException('in use', $command, ['code' => 'ResourceInUseException']),
                'DescribeTable' => new Result(['Table' => [
                    'TableStatus' => $creating ? 'CREATING' : 'ACTIVE',
                    'KeySchema' => [['AttributeName' => 'key', 'KeyType' => 'HASH']],
                ]]),
                default => new Result([]),
            };
        };
        // One answer per call, and the wait describes the table every 20 ms.
        $mock->append(...array_fill(0, 1000, $answer));
        $started = microtime(true);

        try {
            $tables->create(self::definitions());
            $this->fail('expected the set-up to fail');
        } catch (\RuntimeException $e) {
            $this->assertSame('The Dynoxide table cache was still \'CREATING\' ten seconds after it was created.', $e->getMessage());
        }
        $this->assertGreaterThanOrEqual(10.0, microtime(true) - $started);
        $this->assertSame(['cache' => 1], $tables->created());

        $creating = false;
        $this->sent = [];
        $tables->create(self::definitions());

        $this->assertSame(['CreateTable', 'DescribeTable'], $this->sent);
    }

    /**
     * Something else may have made it between the listing and the create,
     * and a table this set doesn't know yet has its key checked.
     */
    public function test_a_new_table_that_is_already_there_has_its_key_checked(): void
    {
        $mock = new MockHandler();
        $tables = new TableSet($this->client($mock));
        $mock->append(
            static fn (CommandInterface $command): DynamoDbException => new DynamoDbException('in use', $command, ['code' => 'ResourceInUseException']),
            new Result(['Table' => ['KeySchema' => [['AttributeName' => 'key', 'KeyType' => 'HASH']]]]),
        );

        $tables->create(self::definitions());

        $this->assertSame(['CreateTable', 'DescribeTable'], $this->sent);
        $this->assertSame([], $tables->created());
    }

    private function client(MockHandler $mock): DynamoDbClient
    {
        return new DynamoDbClient([
            'region' => 'us-east-1',
            'version' => 'latest',
            'credentials' => ['key' => 'dynoxide', 'secret' => 'dynoxide'],
            'handler' => function (CommandInterface $command, mixed $request) use ($mock) {
                $this->sent[] = $command->getName();

                return $mock($command, $request);
            },
        ]);
    }

    private static function active(): Result
    {
        return new Result(['Table' => ['TableStatus' => 'ACTIVE']]);
    }

    private static function definitions(): TableDefinitions
    {
        return TableDefinitions::fromConfig(new Repository([
            'cache' => ['default' => 'dynamodb', 'stores' => ['dynamodb' => ['driver' => 'dynamodb', 'table' => 'cache']]],
        ]));
    }
}
