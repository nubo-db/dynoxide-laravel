<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures\Suites\StrictTiming;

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
}
