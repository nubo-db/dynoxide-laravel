<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures\Suites\Deleted;

use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureReport;
use Dynoxide\Laravel\Tests\Fixtures\Suites\FixtureTestCase;
use Illuminate\Support\Facades\Cache;

/**
 * Names the table the test before deleted with another key, so it's
 * created again with that key rather than refused, then deletes it for the
 * next test case.
 */
final class DOnRekeysTest extends FixtureTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('cache.stores.dynamodb.attributes.key', 'id');
    }

    public function test_writes_to_it_under_another_key(): void
    {
        Cache::put('written', 'yes', 60);

        FixtureReport::record('DOnRekeys', ['tables' => $this->tableNames(), 'value' => Cache::get('written')]);
        $this->assertSame('yes', Cache::get('written'));
        $this->rawClient()->deleteTable(['TableName' => 'cache']);
    }
}
