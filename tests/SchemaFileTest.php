<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests;

use Aws\DynamoDb\DynamoDbClient;
use Dynoxide\Dynoxide;
use Dynoxide\Laravel\Exception\ConfigException;
use Dynoxide\Laravel\SchemaFile;
use Dynoxide\Laravel\TableDefinitions;
use Dynoxide\Server;
use Illuminate\Config\Repository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

final class SchemaFileTest extends PHPUnitTestCase
{
    private const FIXTURES = __DIR__ . '/Fixtures/schemas';

    public function test_describe_table_output_becomes_create_table_input(): void
    {
        $tables = SchemaFile::read(self::FIXTURES . '/describe-table.json');

        $this->assertSame([
            'TableName' => 'items',
            'KeySchema' => [
                ['AttributeName' => 'pk', 'KeyType' => 'HASH'],
                ['AttributeName' => 'sk', 'KeyType' => 'RANGE'],
            ],
            'AttributeDefinitions' => [
                ['AttributeName' => 'pk', 'AttributeType' => 'S'],
                ['AttributeName' => 'sk', 'AttributeType' => 'N'],
                ['AttributeName' => 'gsi1pk', 'AttributeType' => 'S'],
                ['AttributeName' => 'created', 'AttributeType' => 'N'],
            ],
            'BillingMode' => 'PAY_PER_REQUEST',
            'GlobalSecondaryIndexes' => [[
                'IndexName' => 'gsi1',
                'KeySchema' => [
                    ['AttributeName' => 'gsi1pk', 'KeyType' => 'HASH'],
                    ['AttributeName' => 'sk', 'KeyType' => 'RANGE'],
                ],
                'Projection' => ['ProjectionType' => 'INCLUDE', 'NonKeyAttributes' => ['name']],
            ]],
            'LocalSecondaryIndexes' => [[
                'IndexName' => 'by-created',
                'KeySchema' => [
                    ['AttributeName' => 'pk', 'KeyType' => 'HASH'],
                    ['AttributeName' => 'created', 'KeyType' => 'RANGE'],
                ],
                'Projection' => ['ProjectionType' => 'KEYS_ONLY'],
            ]],
            'StreamSpecification' => ['StreamEnabled' => true, 'StreamViewType' => 'NEW_AND_OLD_IMAGES'],
            'TableClass' => 'STANDARD',
        ], array_values($tables)[0]);
    }

    public function test_a_list_gives_a_table_for_each_entry_in_file_order(): void
    {
        $tables = SchemaFile::read(self::FIXTURES . '/list.json');

        $this->assertSame(['orders', 'customers'], array_column(array_values($tables), 'TableName'));
    }

    /**
     * Files written by hand or generated from infrastructure code often wrap
     * CreateTable's own fields in describe-table's {"Table": ...}.
     */
    public function test_create_table_fields_inside_a_table_wrapper_are_kept(): void
    {
        $table = array_values(SchemaFile::read(self::FIXTURES . '/mixed.json'))[0];

        $this->assertSame('PAY_PER_REQUEST', $table['BillingMode']);
        $this->assertSame(['gsi1', 'gsi2'], array_column($table['GlobalSecondaryIndexes'], 'IndexName'));
        $this->assertArrayNotHasKey('ProvisionedThroughput', $table);
        $this->assertSame(['StreamEnabled' => true, 'StreamViewType' => 'NEW_AND_OLD_IMAGES'], $table['StreamSpecification']);
    }

    public function test_a_provisioned_table_keeps_its_throughput(): void
    {
        $table = array_values(SchemaFile::read(self::FIXTURES . '/mixed-provisioned.json'))[0];

        $this->assertSame('PROVISIONED', $table['BillingMode']);
        $this->assertSame(['ReadCapacityUnits' => 5, 'WriteCapacityUnits' => 3], $table['ProvisionedThroughput']);
        $this->assertSame(
            [['ReadCapacityUnits' => 2, 'WriteCapacityUnits' => 1], ['ReadCapacityUnits' => 2, 'WriteCapacityUnits' => 1]],
            array_column($table['GlobalSecondaryIndexes'], 'ProvisionedThroughput'),
        );
    }

    /**
     * CreateTable defaults to PROVISIONED, so throughput with no billing mode
     * means provisioned capacity, as it does to DynamoDB.
     */
    public function test_throughput_with_no_billing_mode_is_provisioned(): void
    {
        $table = array_values(SchemaFile::read(self::FIXTURES . '/provisioned-no-billing-mode.json'))[0];

        $this->assertSame('PROVISIONED', $table['BillingMode']);
        $this->assertSame(['ReadCapacityUnits' => 4, 'WriteCapacityUnits' => 2], $table['ProvisionedThroughput']);
    }

    /**
     * A top-level billing mode wins over the summary, and keeps the
     * throughput that comes with it, zeroed or not, so the file fails the way
     * CreateTable would rather than being quietly changed.
     */
    public function test_a_top_level_billing_mode_wins_over_the_summary(): void
    {
        $table = SchemaFile::toCreateTable([
            'TableName' => 't',
            'KeySchema' => [['AttributeName' => 'id', 'KeyType' => 'HASH']],
            'AttributeDefinitions' => [['AttributeName' => 'id', 'AttributeType' => 'S']],
            'BillingMode' => 'PAY_PER_REQUEST',
            'BillingModeSummary' => ['BillingMode' => 'PROVISIONED'],
            'ProvisionedThroughput' => ['ReadCapacityUnits' => 0, 'WriteCapacityUnits' => 0],
            'TableClass' => 'STANDARD_INFREQUENT_ACCESS',
            'TableClassSummary' => ['TableClass' => 'STANDARD'],
        ]);

        $this->assertSame('PAY_PER_REQUEST', $table['BillingMode']);
        $this->assertSame(['ReadCapacityUnits' => 0, 'WriteCapacityUnits' => 0], $table['ProvisionedThroughput']);
        $this->assertSame('STANDARD_INFREQUENT_ACCESS', $table['TableClass']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badFiles(): iterable
    {
        yield 'missing' => ['missing.json', "doesn't exist"];
        yield 'not JSON' => ['invalid.json', "isn't valid JSON"];
        yield 'no table name' => ['no-table-name.json', 'with a TableName'];
        yield 'a table named twice' => ['duplicate.json', 'names the table "orders" more than once'];
    }

    #[DataProvider('badFiles')]
    public function test_a_bad_file_is_reported_with_its_path(string $file, string $problem): void
    {
        $path = self::FIXTURES . "/{$file}";

        try {
            SchemaFile::read($path);
            $this->fail('expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($path, $e->getMessage());
            $this->assertStringContainsString($problem, $e->getMessage());
        }
    }

    /**
     * What the reader makes of a table's own description creates the same
     * table again, indexes, key types and stream included.
     */
    public function test_a_table_created_from_its_own_description_is_the_same_table(): void
    {
        $server = self::startDynoxide();

        try {
            $client = new DynamoDbClient($server->clientConfig());
            $original = array_values(SchemaFile::read(self::FIXTURES . '/describe-table.json'))[0];
            $client->createTable($original);
            $described = $client->describeTable(['TableName' => 'items'])['Table'];
            $this->assertSame(['StreamEnabled' => true, 'StreamViewType' => 'NEW_AND_OLD_IMAGES'], $described['StreamSpecification']);
            $this->assertSame(['gsi1'], array_column($described['GlobalSecondaryIndexes'], 'IndexName'));
            $this->assertSame(['by-created'], array_column($described['LocalSecondaryIndexes'], 'IndexName'));
            $this->assertContains(['AttributeName' => 'sk', 'AttributeType' => 'N'], $described['AttributeDefinitions']);

            $copy = SchemaFile::toCreateTable(['TableName' => 'items_copy'] + $described);
            $client->createTable($copy);

            $this->assertSame(self::comparable($described), self::comparable($client->describeTable(['TableName' => 'items_copy'])['Table']));
        } finally {
            $server->stop();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixturesForTheServer(): iterable
    {
        yield 'describe-table output' => ['describe-table.json'];
        yield 'CreateTable fields in a Table wrapper' => ['mixed.json'];
        yield 'the same, provisioned' => ['mixed-provisioned.json'];
        yield 'throughput with no billing mode' => ['provisioned-no-billing-mode.json'];
    }

    /**
     * The JSON `dynoxide:serve` hands the server, and the CreateTable calls
     * the test trait makes, give the same tables.
     */
    #[DataProvider('fixturesForTheServer')]
    public function test_the_server_schema_and_create_table_give_the_same_tables(string $file): void
    {
        $definitions = TableDefinitions::fromConfig(new Repository(['dynoxide' => ['schema' => self::FIXTURES . "/{$file}"]]));
        $schema = tempnam(sys_get_temp_dir(), 'dynoxide-schema-');
        file_put_contents($schema, json_encode($definitions->toSchemaJson(), JSON_THROW_ON_ERROR));
        $fromSchema = null;
        $fromCreateTable = null;

        try {
            $fromSchema = self::startDynoxide(['schema' => $schema]);
            $fromCreateTable = self::startDynoxide();
            $created = new DynamoDbClient($fromCreateTable->clientConfig());
            foreach ($definitions->toCreateTableInputs() as $input) {
                $created->createTable($input);
            }
            $loaded = new DynamoDbClient($fromSchema->clientConfig());

            foreach ($definitions->names() as $name) {
                $this->assertSame(
                    self::comparable($created->describeTable(['TableName' => $name])['Table']),
                    self::comparable($loaded->describeTable(['TableName' => $name])['Table']),
                    $name,
                );
            }
        } finally {
            $fromSchema?->stop();
            $fromCreateTable?->stop();
            @unlink($schema);
        }
    }

    /**
     * A description without what differs from one creation to the next.
     *
     * @param array<string, mixed> $table
     * @return array<string, mixed>
     */
    private static function comparable(array $table): array
    {
        $copy = SchemaFile::toCreateTable($table);
        unset($copy['TableName']);
        $copy['BillingMode'] = $table['BillingModeSummary']['BillingMode'] ?? $copy['BillingMode'];

        return $copy;
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function startDynoxide(array $options = []): Server
    {
        return Dynoxide::start(['binary' => getenv('DYNOXIDE_BINARY') ?: null, 'log' => static function (): void {}] + $options);
    }
}
