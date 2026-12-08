<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures\Suites\Declared;

use Dynoxide\Laravel\Testing\DynoxideProcess;
use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureReport;
use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureTestCase;
use PHPUnit\Framework\Attributes\Depends;

/**
 * The app declares `records` in its schema file: a partition and sort key,
 * two global secondary indexes and a stream. Many items share one
 * partition, so emptying it takes more than one batch and has to delete by
 * the whole key.
 */
final class ATest extends FixtureTestCase
{
    public function test_writes_many_items_to_one_partition(): void
    {
        $before = count($this->itemsIn('records'));
        $client = $this->rawClient();
        for ($i = 0; $i < 60; $i++) {
            $client->putItem(['TableName' => 'records', 'Item' => [
                'pk' => ['S' => 'tenant#1'],
                'sk' => ['S' => sprintf('item#%03d', $i)],
                'gsi1pk' => ['S' => 'kind#a'],
            ]]);
        }
        $described = $client->describeTable(['TableName' => 'records'])['Table'];

        FixtureReport::record('written', [
            'before' => $before,
            'after' => count($this->itemsIn('records')),
            'created' => DynoxideProcess::tablesCreated(),
            'indexes' => array_column($described['GlobalSecondaryIndexes'] ?? [], 'IndexName'),
            'stream' => $described['StreamSpecification']['StreamViewType'] ?? null,
        ]);
    }

    #[Depends('test_writes_many_items_to_one_partition')]
    public function test_finds_them_gone(): void
    {
        FixtureReport::record('gone', ['records' => count($this->itemsIn('records'))]);
    }
}
