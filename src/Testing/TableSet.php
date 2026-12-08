<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Testing;

use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Exception\DynamoDbException;
use Dynoxide\Exception\TableResetException;
use Dynoxide\Laravel\Exception\ConfigException;
use Dynoxide\Laravel\TableDefinitions;
use Dynoxide\Server;

/**
 * The tables the app's config and schema file name on the process's server: creating them,
 * checking their keys, and emptying them between tests.
 *
 * @internal The UsesDynoxide trait is the API.
 */
final class TableSet
{
    /**
     * The tables emptied after each test: those the app's config and schema
     * file named, whether this process created them or found them, with what
     * their keys must be.
     *
     * @var array<string, array{shape: array{key: list<string>, indexes: array<string, list<string>>}}>
     */
    private array $tables = [];

    /** Whether the tables may hold items no reset has cleared. */
    private bool $mayHoldItems = false;

    /** @var array<string, int> */
    private array $created = [];

    public function __construct(private readonly DynamoDbClient $client)
    {
    }

    public static function clientFor(Server $server): DynamoDbClient
    {
        return new DynamoDbClient(self::clientConfig($server));
    }

    /**
     * The server's client settings with a two-second connect timeout and a
     * thirty-second answer timeout, so a server that stops answering fails
     * the test rather than hanging the run.
     *
     * @return array<string, mixed>
     */
    public static function clientConfig(Server $server): array
    {
        return $server->clientConfig() + ['http' => ['connect_timeout' => 2, 'timeout' => 30]];
    }

    /**
     * Creates the tables the definitions name that aren't there, and checks
     * the keys and index keys of those that are. One ListTables call shows which tables in
     * the set are still there, so one a test deleted is created again. Each
     * table it creates is waited for until it's ACTIVE: a server with strict
     * timing holds a new table, and each of its indexes, in CREATING until
     * it has been described.
     */
    public function create(TableDefinitions $definitions): void
    {
        $listed = $this->tables === [] ? [] : $this->listTables();

        foreach ($definitions->toCreateTableInputs() as $input) {
            /** @var string $table */
            $table = $input['TableName'];
            $shape = TableDefinitions::keyShape($input);
            $source = $definitions->source($table) ?? 'the app\'s config';

            $known = $this->tables[$table]['shape'] ?? null;
            if ($known !== null && $known !== $shape) {
                throw self::keyMismatch($table, $known, $shape, $source, 'an earlier test case\'s config named it with that key');
            }
            if ($known !== null && isset($listed[$table])) {
                continue;
            }

            try {
                $this->client->createTable($input);
                $this->created[$table] = ($this->created[$table] ?? 0) + 1;
                $this->waitUntilActive($table);
            } catch (DynamoDbException $e) {
                if ($e->getAwsErrorCode() !== 'ResourceInUseException') {
                    throw $e;
                }
                if ($known !== null) {
                    continue;
                }
                /** @var array<array-key, mixed> $described */
                $described = $this->client->describeTable(['TableName' => $table])['Table'] ?? [];
                $existing = TableDefinitions::keyShape($described);
                if ($existing !== $shape) {
                    throw self::keyMismatch($table, $existing, $shape, $source, 'it was made by an earlier run in the same database file, or by the Dynoxide PHPUnit extension\'s schema file');
                }
                $this->mayHoldItems = true;
            }

            $this->tables[$table] = ['shape' => $shape];
        }
    }

    /**
     * Describes the table until it and each of its global secondary indexes
     * are ACTIVE, for up to ten seconds. DynamoDB can report a table ACTIVE
     * while an index on it is still CREATING.
     */
    private function waitUntilActive(string $table): void
    {
        $deadline = microtime(true) + 10;
        while (true) {
            $described = $this->client->describeTable(['TableName' => $table])['Table'] ?? [];
            $status = $described['TableStatus'] ?? null;
            if ($status === 'ACTIVE') {
                foreach ($described['GlobalSecondaryIndexes'] ?? [] as $index) {
                    if (($index['IndexStatus'] ?? 'ACTIVE') !== 'ACTIVE') {
                        $status = "{$index['IndexStatus']} (index {$index['IndexName']})";
                        break;
                    }
                }
            }
            if ($status === 'ACTIVE') {
                return;
            }
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException("The Dynoxide table {$table} was still " . var_export($status, true) . ' ten seconds after it was created.');
            }
            usleep(20_000);
        }
    }

    /**
     * @return array<string, true> the names of the tables on the server
     */
    private function listTables(): array
    {
        $names = [];
        $input = [];
        do {
            $page = $this->client->listTables($input);
            foreach ($page['TableNames'] ?? [] as $name) {
                $names[(string) $name] = true;
            }
            $input = ['ExclusiveStartTableName' => $page['LastEvaluatedTableName'] ?? null];
        } while ($input['ExclusiveStartTableName'] !== null);

        return $names;
    }

    /**
     * Empties the tables before a test that resets them if anything may be
     * left in them, and remembers that a test that doesn't reset may leave
     * items behind.
     */
    public function startTest(bool $resetsTables, Server $server): void
    {
        if ($resetsTables && $this->mayHoldItems) {
            $this->empty($server);
        } elseif (!$resetsTables) {
            $this->mayHoldItems = true;
        }
    }

    /**
     * Deletes every item in the tables the app's config and schema file
     * named, through the server, which reads each table's key itself. Tables
     * a test made for itself aren't touched.
     *
     * @throws TableResetException when the server has stopped, doesn't answer or refuses a call
     */
    public function empty(Server $server): void
    {
        // Until the reset finishes, the next test mustn't assume the tables
        // are empty.
        $this->mayHoldItems = true;
        // A table a test deleted is passed over, and the next set-up creates
        // it again.
        foreach ($server->emptyTables(array_keys($this->tables)) as $missing) {
            unset($this->tables[$missing]);
        }
        $this->mayHoldItems = false;
    }

    /**
     * How many times each table was created. A table that was already there
     * isn't counted.
     *
     * @return array<string, int>
     */
    public function created(): array
    {
        return $this->created;
    }

    /**
     * @param array{key: list<string>, indexes: array<string, list<string>>} $existing
     * @param array{key: list<string>, indexes: array<string, list<string>>} $wanted
     */
    private static function keyMismatch(string $table, array $existing, array $wanted, string $source, string $why): ConfigException
    {
        return new ConfigException(sprintf(
            'The DynamoDB table "%s" is keyed on %s, since %s, but %s now keys it on %s. Delete the '
            . 'database file or change the schema, or give the store a table of its own.',
            $table,
            TableDefinitions::describeKeyShape($existing),
            $why,
            $source,
            TableDefinitions::describeKeyShape($wanted),
        ));
    }
}
