<?php

declare(strict_types=1);

namespace Dynoxide\Laravel;

use Dynoxide\Laravel\Exception\ConfigException;

/**
 * Reads a schema file: one `{"Table": ...}` object or a list of them, as
 * `aws dynamodb describe-table` prints them, and turns each into the
 * arguments CreateTable takes.
 *
 * A DescribeTable response carries read-only fields CreateTable refuses, and
 * keeps the billing mode and table class in summaries. Only the fields
 * CreateTable accepts are copied, so fields a newer AWS CLI adds are
 * ignored. The same fields at the top level, as in a file written by hand
 * in CreateTable's shape, win over the summaries.
 *
 * @internal
 */
final class SchemaFile
{
    /**
     * @return array<string, array<string, mixed>> CreateTable inputs, keyed by
     *         a source label naming the file and the table
     * @throws ConfigException when the file can't be read or a table can't be
     */
    public static function read(string $path): array
    {
        if (!is_file($path)) {
            throw new ConfigException("dynoxide.schema names the schema file {$path}, which doesn't exist.");
        }
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new ConfigException("dynoxide.schema names the schema file {$path}, which can't be read.");
        }
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ConfigException("The schema file {$path} isn't valid JSON: {$e->getMessage()}.", 0, $e);
        }

        $entries = is_array($decoded) && array_is_list($decoded) ? $decoded : [$decoded];
        $tables = [];
        foreach ($entries as $i => $entry) {
            $table = is_array($entry) ? ($entry['Table'] ?? null) : null;
            $name = is_array($table) ? ($table['TableName'] ?? null) : null;
            if (!is_array($table) || !is_string($name) || $name === '') {
                throw new ConfigException(
                    "The schema file {$path} should hold {\"Table\": ...} objects with a TableName, as `aws dynamodb "
                    . 'describe-table` prints them, but ' . (count($entries) === 1 ? 'its table' : "entry {$i}") . " doesn't.",
                );
            }

            $tables["the schema file {$path} (table \"{$name}\")"] = self::toCreateTable($table);
        }

        return $tables;
    }

    /**
     * @param array<array-key, mixed> $table the Table of a DescribeTable response
     * @return array<string, mixed>
     */
    public static function toCreateTable(array $table): array
    {
        $billingMode = $table['BillingMode'] ?? $table['BillingModeSummary']['BillingMode'] ?? null;
        $billingFromSummary = !isset($table['BillingMode']) && $billingMode !== null;
        $throughput = self::throughput($table['ProvisionedThroughput'] ?? null);
        // An on-demand table's description still carries zeroed throughput,
        // on the table and on each index, which CreateTable refuses. A file
        // that names the billing mode itself keeps what it says, and fails
        // the way CreateTable would.
        $dropThroughput = $billingFromSummary && $billingMode === 'PAY_PER_REQUEST';
        if ($billingMode === null) {
            $billingMode = $throughput === null ? 'PAY_PER_REQUEST' : 'PROVISIONED';
        }

        $input = [
            'TableName' => $table['TableName'],
            'KeySchema' => self::keySchema($table['KeySchema'] ?? []),
            'AttributeDefinitions' => array_values(array_map(
                static fn (array $definition): array => [
                    'AttributeName' => (string) ($definition['AttributeName'] ?? ''),
                    'AttributeType' => (string) ($definition['AttributeType'] ?? ''),
                ],
                array_filter((array) ($table['AttributeDefinitions'] ?? []), 'is_array'),
            )),
            'BillingMode' => $billingMode,
        ];
        if ($throughput !== null && !$dropThroughput) {
            $input['ProvisionedThroughput'] = $throughput;
        }

        $gsis = [];
        foreach ((array) ($table['GlobalSecondaryIndexes'] ?? []) as $index) {
            if (!is_array($index)) {
                continue;
            }
            $gsi = self::index($index);
            $indexThroughput = self::throughput($index['ProvisionedThroughput'] ?? null);
            if ($indexThroughput !== null && !$dropThroughput) {
                $gsi['ProvisionedThroughput'] = $indexThroughput;
            }
            $gsis[] = $gsi;
        }
        if ($gsis !== []) {
            $input['GlobalSecondaryIndexes'] = $gsis;
        }

        $lsis = array_values(array_map(self::index(...), array_filter((array) ($table['LocalSecondaryIndexes'] ?? []), 'is_array')));
        if ($lsis !== []) {
            $input['LocalSecondaryIndexes'] = $lsis;
        }

        $stream = $table['StreamSpecification'] ?? null;
        if (is_array($stream) && isset($stream['StreamEnabled'])) {
            $input['StreamSpecification'] = ['StreamEnabled' => (bool) $stream['StreamEnabled']]
                + (isset($stream['StreamViewType']) ? ['StreamViewType' => (string) $stream['StreamViewType']] : []);
        }

        $tableClass = $table['TableClass'] ?? $table['TableClassSummary']['TableClass'] ?? null;
        if (is_string($tableClass) && $tableClass !== '') {
            $input['TableClass'] = $tableClass;
        }

        return $input;
    }

    /**
     * @param array<array-key, mixed> $index
     * @return array<string, mixed>
     */
    private static function index(array $index): array
    {
        $projection = (array) ($index['Projection'] ?? []);
        $copied = ['ProjectionType' => (string) ($projection['ProjectionType'] ?? 'ALL')];
        if (isset($projection['NonKeyAttributes'])) {
            $copied['NonKeyAttributes'] = array_values(array_map('strval', (array) $projection['NonKeyAttributes']));
        }

        return [
            'IndexName' => (string) ($index['IndexName'] ?? ''),
            'KeySchema' => self::keySchema($index['KeySchema'] ?? []),
            'Projection' => $copied,
        ];
    }

    /**
     * @return list<array{AttributeName: string, KeyType: string}>
     */
    private static function keySchema(mixed $keySchema): array
    {
        return array_values(array_map(
            static fn (array $key): array => [
                'AttributeName' => (string) ($key['AttributeName'] ?? ''),
                'KeyType' => (string) ($key['KeyType'] ?? ''),
            ],
            array_filter((array) $keySchema, 'is_array'),
        ));
    }

    /**
     * @return array{ReadCapacityUnits: int, WriteCapacityUnits: int}|null
     */
    private static function throughput(mixed $throughput): ?array
    {
        if (!is_array($throughput) || !isset($throughput['ReadCapacityUnits'], $throughput['WriteCapacityUnits'])) {
            return null;
        }

        return [
            'ReadCapacityUnits' => (int) $throughput['ReadCapacityUnits'],
            'WriteCapacityUnits' => (int) $throughput['WriteCapacityUnits'],
        ];
    }
}
