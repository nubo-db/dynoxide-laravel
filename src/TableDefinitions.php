<?php

declare(strict_types=1);

namespace Dynoxide\Laravel;

use Dynoxide\Laravel\Exception\ConfigException;
use Illuminate\Contracts\Config\Repository;

/**
 * The DynamoDB tables an app needs: one for each `dynamodb` cache store, one
 * for a `dynamodb` failed-job store, and those the app declares in the
 * schema file `dynoxide.schema` names. Sessions on DynamoDB go through a
 * cache store, so they need no table of their own.
 *
 * A `dynamodb` store with no table is skipped unless the app uses it (as
 * the default store, the rate limiter's, the session store, or behind a
 * failover store that is one of those), so a store whose table only
 * production names doesn't stop the tests.
 */
final class TableDefinitions
{
    /**
     * @param array<string, array{source: string, declared: bool, input: array<string, mixed>}> $tables
     *        keyed by table name, in the order the config names them, then the schema file
     */
    private function __construct(private readonly array $tables)
    {
    }

    /**
     * @param string|null $basePath what a relative `dynoxide.schema` path is
     *        relative to, usually the app's base path. Without one it is
     *        relative to the working directory.
     */
    public static function fromConfig(Repository $config, ?string $basePath = null): self
    {
        $tables = [];
        $inUse = CacheStoresInUse::names($config);

        foreach ((array) $config->get('cache.stores', []) as $name => $store) {
            if (!is_array($store) || ($store['driver'] ?? null) !== 'dynamodb') {
                continue;
            }
            if (in_array($store['table'] ?? null, [null, ''], true) && !in_array((string) $name, $inUse, true)) {
                continue;
            }

            $path = "cache.stores.{$name}";
            $key = $store['attributes']['key'] ?? 'key';
            if (!is_string($key) || $key === '') {
                throw new ConfigException("{$path}.attributes.key must be a non-empty string.");
            }

            self::add($tables, $path, false, self::stringKeyedTable(self::tableName($store, $path), [
                ['AttributeName' => $key, 'KeyType' => 'HASH'],
            ]));
        }

        $failed = $config->get('queue.failed');
        if (is_array($failed) && ($failed['driver'] ?? null) === 'dynamodb') {
            self::add($tables, 'queue.failed', false, self::stringKeyedTable(self::tableName($failed, 'queue.failed'), [
                ['AttributeName' => 'application', 'KeyType' => 'HASH'],
                ['AttributeName' => 'uuid', 'KeyType' => 'RANGE'],
            ]));
        }

        $schema = $config->get('dynoxide.schema');
        if ($schema !== null && $schema !== '') {
            if (!is_string($schema)) {
                throw new ConfigException('dynoxide.schema must be the path of a schema file, but it is ' . get_debug_type($schema) . '.');
            }
            foreach (SchemaFile::read(self::resolve($schema, $basePath)) as $source => $input) {
                self::add($tables, $source, true, $input);
            }
        }

        return new self($tables);
    }

    public function isEmpty(): bool
    {
        return $this->tables === [];
    }

    /**
     * Whether the app declares tables of its own in a schema file.
     */
    public function declaresTables(): bool
    {
        foreach ($this->tables as $table) {
            if ($table['declared']) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->tables);
    }

    /**
     * Where each table's definition came from: a config path such as
     * `cache.stores.dynamodb`, or the schema file.
     */
    public function source(string $table): ?string
    {
        return $this->tables[$table]['source'] ?? null;
    }

    /**
     * Arguments for the AWS SDK's DynamoDbClient::createTable(), one per table.
     *
     * @return list<array<string, mixed>>
     */
    public function toCreateTableInputs(): array
    {
        return array_values(array_map(static fn (array $table): array => $table['input'], $this->tables));
    }

    /**
     * The tables as DescribeTable responses, the shape `dynoxide --schema`
     * reads. Encode it with json_encode() and write it to a file.
     *
     * @return list<array{Table: array<string, mixed>}>
     */
    public function toSchemaJson(): array
    {
        return array_map(static function (array $input): array {
            $table = $input;
            unset($table['BillingMode'], $table['TableClass']);
            $table['BillingModeSummary'] = ['BillingMode' => $input['BillingMode']];
            if (isset($input['TableClass'])) {
                $table['TableClassSummary'] = ['TableClass' => $input['TableClass']];
            }

            return ['Table' => $table];
        }, $this->toCreateTableInputs());
    }

    /**
     * What has to match between two definitions of one table for items to
     * mean the same in both: the key attributes with their roles and types,
     * and each index's name and key. Takes a CreateTable input or the Table
     * of a DescribeTable response. Projections, streams and billing aren't
     * compared: a difference there doesn't change what an item's key is.
     *
     * @param array<array-key, mixed> $table
     * @return array{key: list<string>, indexes: array<string, list<string>>}
     */
    public static function keyShape(array $table): array
    {
        $types = [];
        foreach ((array) ($table['AttributeDefinitions'] ?? []) as $definition) {
            if (is_array($definition)) {
                $types[(string) ($definition['AttributeName'] ?? '')] = (string) ($definition['AttributeType'] ?? '');
            }
        }
        $describe = static function (mixed $keySchema) use ($types): array {
            $parts = [];
            foreach ((array) $keySchema as $key) {
                if (is_array($key)) {
                    $name = (string) ($key['AttributeName'] ?? '');
                    $parts[] = "{$name} {$key['KeyType']}" . (isset($types[$name]) && $types[$name] !== '' ? " ({$types[$name]})" : '');
                }
            }

            return $parts;
        };

        $indexes = [];
        foreach (['GlobalSecondaryIndexes', 'LocalSecondaryIndexes'] as $kind) {
            foreach ((array) ($table[$kind] ?? []) as $index) {
                if (is_array($index)) {
                    $indexes[(string) ($index['IndexName'] ?? '')] = $describe($index['KeySchema'] ?? []);
                }
            }
        }
        ksort($indexes);

        return ['key' => $describe($table['KeySchema'] ?? []), 'indexes' => $indexes];
    }

    /**
     * @param array{key: list<string>, indexes: array<string, list<string>>} $shape
     */
    public static function describeKeyShape(array $shape): string
    {
        $text = implode(', ', $shape['key']);
        foreach ($shape['indexes'] as $name => $key) {
            $text .= "; index {$name} on " . implode(', ', $key);
        }

        return $text;
    }

    /**
     * Laravel reads `table` with no default, so a missing one is reported
     * rather than guessed.
     *
     * @param array<array-key, mixed> $config
     */
    private static function tableName(array $config, string $path): string
    {
        $table = $config['table'] ?? null;
        if (!is_string($table) || $table === '') {
            throw new ConfigException("{$path}.table must name the DynamoDB table, but it is " . ($table === null ? 'not set' : 'empty or not a string') . '.');
        }

        return $table;
    }

    /**
     * A table for one of Laravel's drivers. Every key attribute is a string:
     * Laravel writes cache keys, application names and job UUIDs as `S`.
     *
     * @param list<array{AttributeName: string, KeyType: string}> $keySchema
     * @return array<string, mixed>
     */
    private static function stringKeyedTable(string $name, array $keySchema): array
    {
        return [
            'TableName' => $name,
            'KeySchema' => $keySchema,
            'AttributeDefinitions' => array_map(
                static fn (array $key): array => ['AttributeName' => $key['AttributeName'], 'AttributeType' => 'S'],
                $keySchema,
            ),
            'BillingMode' => 'PAY_PER_REQUEST',
        ];
    }

    /**
     * Two sources may name one table if its keys agree. A declared table's
     * definition is kept over one of Laravel's, since it carries the indexes
     * and stream settings the app relies on.
     *
     * @param array<string, array{source: string, declared: bool, input: array<string, mixed>}> $tables
     * @param array<string, mixed> $input
     */
    private static function add(array &$tables, string $source, bool $declared, array $input): void
    {
        /** @var string $name */
        $name = $input['TableName'];
        $existing = $tables[$name] ?? null;

        if ($existing === null) {
            $tables[$name] = ['source' => $source, 'declared' => $declared, 'input' => $input];

            return;
        }

        $existingShape = self::keyShape($existing['input']);
        $shape = self::keyShape($input);
        if ($existingShape['key'] !== $shape['key'] || ($existing['declared'] && $declared && $existingShape !== $shape)) {
            throw new ConfigException(sprintf(
                '%s and %s both use the DynamoDB table "%s" but with different keys (%s and %s). Give one of them its own table.',
                $existing['source'],
                $source,
                $name,
                self::describeKeyShape($existingShape),
                self::describeKeyShape($shape),
            ));
        }

        if ($declared && !$existing['declared']) {
            $tables[$name] = ['source' => $source, 'declared' => true, 'input' => $input];
        }
    }

    private static function resolve(string $path, ?string $basePath): string
    {
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
        if ($absolute || $basePath === null) {
            return $path;
        }

        return rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR . $path;
    }
}
