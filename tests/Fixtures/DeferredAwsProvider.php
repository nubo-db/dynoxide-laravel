<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests\Fixtures;

use Aws\Sdk;
use Illuminate\Contracts\Support\DeferrableProvider;
use Illuminate\Support\ServiceProvider;

/**
 * An app's deferred provider that binds the Sdk as `aws` and aliases it, so
 * the alias exists only once something asks for the Sdk.
 */
final class DeferredAwsProvider extends ServiceProvider implements DeferrableProvider
{
    public function register(): void
    {
        $this->app->singleton('aws', static fn (): Sdk => new Sdk([
            'region' => 'eu-west-2',
            'version' => 'latest',
            'credentials' => ['key' => 'app', 'secret' => 'app'],
            'endpoint' => 'http://127.0.0.1:1',
        ]));
        $this->app->alias('aws', Sdk::class);
    }

    /**
     * @return list<string>
     */
    public function provides(): array
    {
        return ['aws', Sdk::class];
    }
}
