<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Tests;

use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDbStreams\DynamoDbStreamsClient;
use Aws\Sdk;
use Dynoxide\Laravel\Exception\ConfigException;
use Dynoxide\Laravel\Testing\AppClients;
use Dynoxide\Laravel\Testing\UsesDynoxide;
use Dynoxide\Laravel\Tests\Fixtures\AppDynamoDb;
use Dynoxide\Laravel\Tests\Fixtures\AppDynamoDbClient;
use Dynoxide\Laravel\Tests\Fixtures\DeferredAwsProvider;
use Dynoxide\Laravel\Tests\Fixtures\TracedDynamoDbClient;
use Illuminate\Foundation\Application;
use Mockery\MockInterface;
use PHPUnit\Framework\MockObject\Stub;

/**
 * An app that binds its own DynamoDB clients, with an endpoint hard-coded
 * to a port where nothing listens, as an app's service provider might when
 * it reads the endpoint from somewhere the test environment doesn't reach.
 */
final class AppClientsTest extends TestCase
{
    use UsesDynoxide;

    private const NOWHERE = 'http://127.0.0.1:1';

    /** The bindings each test's app makes, by test name. */
    private const ENVIRONMENTS = [
        'test_a_client_bound_as_a_singleton_reaches_dynoxide' => 'bindASingleton',
        'test_a_client_resolved_in_boot_is_replaced' => 'resolveASingletonInBoot',
        'test_a_singleton_resolves_to_dynoxide_every_time' => 'bindASingleton',
        'test_a_non_shared_binding_resolves_to_dynoxide_every_time' => 'bindNonShared',
        'test_an_instance_resolves_to_dynoxide_every_time' => 'bindAnInstance',
        'test_a_streams_client_reaches_dynoxide' => 'bindAStreamsClient',
        'test_the_sdks_dynamodb_clients_reach_dynoxide_and_other_services_keep_their_settings' => 'bindAnSdk',
        'test_the_sdk_bound_as_aws_with_an_alias_is_replaced' => 'bindAnSdkAsAws',
        'test_an_endpoint_given_where_the_sdk_creates_a_client_is_kept' => 'bindAnSdk',
        'test_a_singleton_that_captured_the_client_in_boot_keeps_the_old_one' => 'captureTheClientInBoot',
        'test_opted_out_a_client_resolved_in_the_test_that_points_elsewhere_fails_before_its_first_call' => 'bindUnderOtherNames',
        'test_opted_out_a_client_from_the_environment_passes' => 'bindAClientFromTheEnvironment',
        'test_an_apps_own_subclass_is_rebuilt_as_that_subclass' => 'bindASubclass',
        'test_an_sdk_with_a_profile_and_fips_reaches_dynoxide' => 'bindAnSdkWithAProfileAndFips',
        'test_a_phpunit_stub_bound_before_the_set_up_is_left_alone' => 'bindAStub',
        'test_opted_out_a_phpunit_stub_bound_before_the_set_up_is_left_alone' => 'bindAStub',
        'test_a_mock_bound_before_the_set_up_is_left_alone' => 'bindAMock',
        'test_opted_out_a_mock_bound_before_the_set_up_is_left_alone' => 'bindAMock',
        'test_a_client_bound_under_another_name_is_checked_but_not_replaced' => 'bindUnderAnotherName',
        'test_a_client_bound_but_never_resolved_is_not_resolved_to_check_it' => 'bindASingleton',
        'test_a_facade_used_in_boot_reaches_dynoxide' => 'useAFacadeInBoot',
        'test_opted_out_an_sdk_or_streams_client_pointing_elsewhere_is_refused' => 'bindAnSdkAndAStreamsClient',
        'test_with_the_sdk_aliased_another_sdk_pointing_elsewhere_is_refused' => 'bindAnSdkAsAwsAndAnother',
    ];

    private const OPTED_OUT = [
        'test_opted_out_a_client_resolved_in_the_test_that_points_elsewhere_fails_before_its_first_call',
        'test_opted_out_a_client_from_the_environment_passes',
        'test_opted_out_a_phpunit_stub_bound_before_the_set_up_is_left_alone',
        'test_opted_out_an_sdk_or_streams_client_pointing_elsewhere_is_refused',
        'test_opted_out_a_mock_bound_before_the_set_up_is_left_alone',
    ];

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $environment = self::ENVIRONMENTS[$this->name()] ?? null;
        if ($environment !== null) {
            $this->{$environment}($app);
        }
    }

    protected function dynoxideReplacesClients(): bool
    {
        return !in_array($this->name(), self::OPTED_OUT, true);
    }

    public function test_a_client_bound_as_a_singleton_reaches_dynoxide(): void
    {
        $client = $this->app->make(DynamoDbClient::class);
        $this->createTable($client, 'things');
        $client->putItem(['TableName' => 'things', 'Item' => ['id' => ['S' => 'one']]]);

        $this->assertSame($this->dynoxideServer()->endpoint, (string) $client->getEndpoint());
        $this->assertSame('one', $client->getItem(['TableName' => 'things', 'Key' => ['id' => ['S' => 'one']]])['Item']['id']['S']);
        $this->assertSame($this->dynoxideServer()->region, $client->getRegion());
    }

    public function test_a_client_resolved_in_boot_is_replaced(): void
    {
        $this->assertSame($this->dynoxideServer()->endpoint, (string) $this->app->make(DynamoDbClient::class)->getEndpoint());
    }

    public function test_a_singleton_resolves_to_dynoxide_every_time(): void
    {
        $this->assertResolvesToDynoxideTwice();
    }

    public function test_a_non_shared_binding_resolves_to_dynoxide_every_time(): void
    {
        $this->assertResolvesToDynoxideTwice();
    }

    public function test_an_instance_resolves_to_dynoxide_every_time(): void
    {
        $this->assertResolvesToDynoxideTwice();
    }

    public function test_a_streams_client_reaches_dynoxide(): void
    {
        $streams = $this->app->make(DynamoDbStreamsClient::class);

        $this->assertSame($this->dynoxideServer()->endpoint, (string) $streams->getEndpoint());
        $this->assertSame([], $streams->listStreams()['Streams'] ?? []);
    }

    public function test_the_sdks_dynamodb_clients_reach_dynoxide_and_other_services_keep_their_settings(): void
    {
        $sdk = $this->app->make(Sdk::class);

        $this->assertSame($this->dynoxideServer()->endpoint, (string) $sdk->createDynamoDb()->getEndpoint());
        $this->assertSame($this->dynoxideServer()->endpoint, (string) $sdk->createDynamoDbStreams()->getEndpoint());
        $this->assertSame('http://s3.example.test', (string) $sdk->createS3()->getEndpoint());
        // The app's own DynamoDb section is replaced whole: its region goes
        // with it.
        $this->assertSame($this->dynoxideServer()->region, $sdk->createDynamoDb()->getRegion());
        $this->createTable($sdk->createDynamoDb(), 'through_the_sdk');
    }

    public function test_the_sdk_bound_as_aws_with_an_alias_is_replaced(): void
    {
        $this->assertSame($this->dynoxideServer()->endpoint, (string) $this->app->make('aws')->createDynamoDb()->getEndpoint());
        $this->assertSame($this->app->make('aws'), $this->app->make(Sdk::class));
    }

    /**
     * Arguments given where a client is created win over the Sdk's own, so
     * the trait can't reach them, and the guard never sees the client.
     */
    public function test_an_endpoint_given_where_the_sdk_creates_a_client_is_kept(): void
    {
        $client = $this->app->make(Sdk::class)->createDynamoDb(['endpoint' => self::NOWHERE]);

        $this->assertSame(self::NOWHERE, (string) $client->getEndpoint());
    }

    public function test_a_singleton_that_captured_the_client_in_boot_keeps_the_old_one(): void
    {
        $this->assertSame(self::NOWHERE, (string) $this->app->make('records')->client->getEndpoint());
        $this->assertSame($this->dynoxideServer()->endpoint, (string) $this->app->make(DynamoDbClient::class)->getEndpoint());
    }

    public function test_opted_out_a_client_resolved_in_the_test_that_points_elsewhere_fails_before_its_first_call(): void
    {
        // Each is refused every time it's resolved: a refused singleton
        // isn't left in the container to be handed out unchecked.
        foreach (['singleton', 'bound', 'singleton'] as $abstract) {
            try {
                $this->app->make("{$abstract}-client");
                $this->fail("expected the {$abstract} client to be refused");
            } catch (ConfigException $e) {
                $name = $abstract === 'singleton' ? 'singleton-client' : 'Aws\DynamoDb\DynamoDbClient that the container built';
                $this->assertStringStartsWith("The app's {$name} points at " . self::NOWHERE, $e->getMessage());
                $this->assertStringContainsString($this->dynoxideServer()->endpoint, $e->getMessage());
                $this->assertStringContainsString('opts out with dynoxideReplacesClients()', $e->getMessage());
            }
        }
        // A non-shared binding is checked each time it's built.
        $this->expectException(ConfigException::class);
        $this->app->make('bound-client');
    }

    public function test_opted_out_a_client_from_the_environment_passes(): void
    {
        $this->assertSame($this->dynoxideServer()->endpoint, (string) $this->app->make(DynamoDbClient::class)->getEndpoint());
    }

    public function test_an_apps_own_subclass_is_rebuilt_as_that_subclass(): void
    {
        $client = $this->app->make(DynamoDbClient::class);

        $this->assertInstanceOf(AppDynamoDbClient::class, $client);
        $this->assertSame($this->dynoxideServer()->endpoint, (string) $client->getEndpoint());
        $this->createTable($client, 'through_a_subclass');
    }

    /**
     * An Sdk passes its top-level settings to each client it makes, so a
     * profile or FIPS setting there mustn't reach the DynamoDB section.
     */
    public function test_an_sdk_with_a_profile_and_fips_reaches_dynoxide(): void
    {
        $sdk = $this->app->make(Sdk::class);

        $this->createTable($sdk->createDynamoDb(), 'through_a_profiled_sdk');
        $this->assertSame($this->dynoxideServer()->endpoint, (string) $sdk->createDynamoDbStreams()->getEndpoint());
    }

    /**
     * A PHPUnit stub the app binds as it boots, and resolves there, goes
     * through both the replacement and the set-up check. Neither touches it.
     */
    public function test_a_phpunit_stub_bound_before_the_set_up_is_left_alone(): void
    {
        $this->assertInstanceOf(Stub::class, $this->app->make(DynamoDbClient::class));
    }

    public function test_opted_out_a_phpunit_stub_bound_before_the_set_up_is_left_alone(): void
    {
        $this->assertInstanceOf(Stub::class, $this->app->make(DynamoDbClient::class));
    }

    /**
     * A mock the app binds as it boots, and resolves there, goes through
     * both the replacement and the set-up check. Neither touches it.
     */
    public function test_a_mock_bound_before_the_set_up_is_left_alone(): void
    {
        $this->assertInstanceOf(MockInterface::class, $this->app->make(DynamoDbClient::class));
    }

    public function test_opted_out_a_mock_bound_before_the_set_up_is_left_alone(): void
    {
        $this->assertInstanceOf(MockInterface::class, $this->app->make(DynamoDbClient::class));
    }

    public function test_a_client_bound_under_another_name_is_checked_but_not_replaced(): void
    {
        foreach ([1, 2] as $time) {
            try {
                $this->app->make('dynamo');
                $this->fail("expected resolution {$time} to be refused");
            } catch (ConfigException $e) {
                $this->assertStringStartsWith("The app's dynamo points at " . self::NOWHERE, $e->getMessage());
                $this->assertStringContainsString('points only the clients bound as', $e->getMessage());
            }
        }
    }

    /**
     * Held under a name the trait doesn't replace, as boot() might leave
     * it: the set-up refuses it.
     */
    public function test_a_client_held_under_another_name_fails_the_set_up(): void
    {
        $this->app->instance('dynamo', self::nowhere(DynamoDbClient::class));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("The app's dynamo points at " . self::NOWHERE);

        AppClients::guard($this->app, $this->dynoxideServer());
    }

    public function test_a_client_held_under_another_name_with_the_replacement_off_is_told_how_to_fix_it(): void
    {
        $this->app->instance('dynamo', self::nowhere(DynamoDbClient::class));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Bind it as one of those and remove the opt-out');

        AppClients::guard($this->app, $this->dynoxideServer(), false);
    }

    public function test_a_facade_used_in_boot_reaches_dynoxide(): void
    {
        $this->assertSame($this->dynoxideServer()->endpoint, (string) AppDynamoDb::getEndpoint());
    }

    public function test_opted_out_an_sdk_or_streams_client_pointing_elsewhere_is_refused(): void
    {
        $refusals = [
            Sdk::class => 'Aws\Sdk (its DynamoDB client) points at ' . self::NOWHERE,
            DynamoDbStreamsClient::class => 'Aws\DynamoDbStreams\DynamoDbStreamsClient points at ' . self::NOWHERE,
        ];
        foreach ($refusals as $abstract => $message) {
            try {
                $this->app->make($abstract);
                $this->fail("expected {$abstract} to be refused");
            } catch (ConfigException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
                $this->assertStringContainsString('dynoxideReplacesClients()', $e->getMessage());
            }
        }
    }

    public function test_a_client_bound_but_never_resolved_is_not_resolved_to_check_it(): void
    {
        $this->assertFalse($this->app->resolved(DynamoDbClient::class));
    }

    public function test_nothing_is_bound_that_the_app_did_not_bind(): void
    {
        $this->assertFalse($this->app->bound(DynamoDbClient::class));
        $this->assertFalse($this->app->bound(DynamoDbStreamsClient::class));
        $this->assertFalse($this->app->bound(Sdk::class));
    }

    /**
     * Resolved before the guard ran, as boot() might, with the replacement
     * off: the set-up refuses it.
     */
    public function test_a_resolved_client_pointing_elsewhere_fails_the_set_up(): void
    {
        $this->app->instance(DynamoDbClient::class, self::nowhere(DynamoDbClient::class));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Aws\DynamoDb\DynamoDbClient points at ' . self::NOWHERE);

        AppClients::guard($this->app, $this->dynoxideServer());
    }

    /**
     * Aliasing an abstract to a name, as `aws/aws-sdk-php-laravel` does,
     * mustn't stop the check on a client of that type under another name.
     */
    public function test_with_the_sdk_aliased_another_sdk_pointing_elsewhere_is_refused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("The app's Aws\\Sdk that the container built (its DynamoDB client) points at " . self::NOWHERE);

        $this->app->make('aws.other');
    }

    /**
     * A deferred provider's alias doesn't exist until the Sdk is first
     * asked for, after the set-up.
     */
    public function test_an_sdk_a_deferred_provider_binds_and_aliases_is_replaced(): void
    {
        $this->app->addDeferredServices(['aws' => DeferredAwsProvider::class, Sdk::class => DeferredAwsProvider::class]);
        AppClients::pointAt($this->app, $this->dynoxideServer());
        AppClients::guard($this->app, $this->dynoxideServer());

        $sdk = $this->app->make('aws');

        $this->assertSame($this->dynoxideServer()->endpoint, (string) $sdk->createDynamoDb()->getEndpoint());
        $this->assertSame($sdk, $this->app->make(Sdk::class));
    }

    /**
     * A subclass whose constructor takes more than the settings can't be
     * rebuilt, so the set-up says what to do instead.
     */
    public function test_a_subclass_with_a_constructor_of_its_own_fails_the_set_up_saying_why(): void
    {
        $this->app->instance(DynamoDbClient::class, new TracedDynamoDbClient(['region' => 'eu-west-2', 'version' => 'latest'], new \stdClass()));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(TracedDynamoDbClient::class . ', whose constructor takes more than the SDK\'s settings');

        AppClients::pointAt($this->app, $this->dynoxideServer());
    }

    /**
     * An endpoint written with a trailing slash or its scheme's default port
     * is the same endpoint.
     */
    public function test_the_same_endpoint_written_differently_passes(): void
    {
        $server = $this->dynoxideServer();
        $this->app->instance(DynamoDbClient::class, new DynamoDbClient(['endpoint' => $server->endpoint . '/'] + $server->clientConfig()));

        AppClients::guard($this->app, $server);

        $this->assertTrue($this->app->resolved(DynamoDbClient::class));
    }

    private function bindASingleton(Application $app): void
    {
        $app->singleton(DynamoDbClient::class, static fn (): DynamoDbClient => self::nowhere(DynamoDbClient::class));
    }

    private function resolveASingletonInBoot(Application $app): void
    {
        $this->bindASingleton($app);
        $app->booted(static fn (Application $app): DynamoDbClient => $app->make(DynamoDbClient::class));
    }

    private function bindAMock(Application $app): void
    {
        $app->instance(DynamoDbClient::class, \Mockery::mock(DynamoDbClient::class));
        $app->booted(static fn (Application $app): DynamoDbClient => $app->make(DynamoDbClient::class));
    }

    private function useAFacadeInBoot(Application $app): void
    {
        $this->bindASingleton($app);
        $app->booted(static fn (): string => (string) AppDynamoDb::getEndpoint());
    }

    private function bindAnSdkAndAStreamsClient(Application $app): void
    {
        $this->bindAnSdk($app);
        $this->bindAStreamsClient($app);
    }

    private function bindASubclass(Application $app): void
    {
        // The SDK works the service out from the class name, so a subclass
        // names it.
        $app->singleton(DynamoDbClient::class, static fn (): DynamoDbClient => new AppDynamoDbClient([
            'service' => 'dynamodb',
            'endpoint' => self::NOWHERE,
            'region' => 'eu-west-2',
            'version' => 'latest',
        ]));
        $app->booted(static fn (Application $app): DynamoDbClient => $app->make(DynamoDbClient::class));
    }

    private function bindAnSdkWithAProfileAndFips(Application $app): void
    {
        $app->singleton(Sdk::class, static fn (): Sdk => new Sdk([
            'region' => 'eu-west-2',
            'version' => 'latest',
            'profile' => 'no-such-profile',
            'use_fips_endpoint' => true,
            'DynamoDb' => ['endpoint' => self::NOWHERE],
        ]));
    }

    private function bindAStub(Application $app): void
    {
        $app->singleton(DynamoDbClient::class, fn (): DynamoDbClient => $this->createStub(DynamoDbClient::class));
        $app->booted(static fn (Application $app): DynamoDbClient => $app->make(DynamoDbClient::class));
    }

    private function bindNonShared(Application $app): void
    {
        $app->bind(DynamoDbClient::class, static fn (): DynamoDbClient => self::nowhere(DynamoDbClient::class));
    }

    private function bindAnInstance(Application $app): void
    {
        $app->instance(DynamoDbClient::class, self::nowhere(DynamoDbClient::class));
    }

    /**
     * Names the trait doesn't replace. The guard still checks what they
     * build, since it checks every DynamoDB client the container makes.
     */
    private function bindUnderOtherNames(Application $app): void
    {
        $app->singleton('singleton-client', static fn (): DynamoDbClient => self::nowhere(DynamoDbClient::class));
        $app->bind('bound-client', static fn (): DynamoDbClient => self::nowhere(DynamoDbClient::class));
    }

    private function assertResolvesToDynoxideTwice(): void
    {
        foreach ([1, 2] as $time) {
            $this->assertSame(
                $this->dynoxideServer()->endpoint,
                (string) $this->app->make(DynamoDbClient::class)->getEndpoint(),
                "resolution {$time}",
            );
        }
    }

    private function bindAStreamsClient(Application $app): void
    {
        $app->singleton(DynamoDbStreamsClient::class, static fn (): DynamoDbStreamsClient => self::nowhere(DynamoDbStreamsClient::class));
    }

    private function bindAnSdk(Application $app): void
    {
        $app->singleton(Sdk::class, static fn (): Sdk => new Sdk([
            'region' => 'eu-west-2',
            'version' => 'latest',
            'credentials' => ['key' => 'app', 'secret' => 'app'],
            'S3' => ['endpoint' => 'http://s3.example.test'],
            'DynamoDb' => ['endpoint' => self::NOWHERE, 'region' => 'eu-west-3'],
        ]));
    }

    private function bindAnSdkAsAwsAndAnother(Application $app): void
    {
        $this->bindAnSdkAsAws($app);
        $app->bind('aws.other', static fn (): Sdk => new Sdk([
            'region' => 'eu-west-2',
            'version' => 'latest',
            'credentials' => ['key' => 'app', 'secret' => 'app'],
            'endpoint' => self::NOWHERE,
        ]));
    }

    private function bindAnSdkAsAws(Application $app): void
    {
        $app->singleton('aws', static fn (): Sdk => new Sdk([
            'region' => 'eu-west-2',
            'version' => 'latest',
            'credentials' => ['key' => 'app', 'secret' => 'app'],
            'DynamoDb' => ['endpoint' => self::NOWHERE],
        ]));
        $app->alias('aws', Sdk::class);
    }

    private function captureTheClientInBoot(Application $app): void
    {
        $this->bindASingleton($app);
        $app->singleton('records', static fn (Application $app): object => new class ($app->make(DynamoDbClient::class)) {
            public function __construct(public readonly DynamoDbClient $client)
            {
            }
        });
        $app->booted(static fn (Application $app): object => $app->make('records'));
    }

    private function bindAClientFromTheEnvironment(Application $app): void
    {
        $app->singleton(DynamoDbClient::class, static fn (): DynamoDbClient => new DynamoDbClient([
            'region' => 'eu-west-2',
            'version' => 'latest',
            'endpoint' => env('DYNAMODB_ENDPOINT'),
        ]));
    }

    private function bindUnderAnotherName(Application $app): void
    {
        $app->singleton('dynamo', static fn (): DynamoDbClient => self::nowhere(DynamoDbClient::class));
    }

    /**
     * @template T of DynamoDbClient|DynamoDbStreamsClient
     * @param class-string<T> $class
     * @return T
     */
    private static function nowhere(string $class): DynamoDbClient|DynamoDbStreamsClient
    {
        return new $class([
            'endpoint' => self::NOWHERE,
            'region' => 'eu-west-2',
            'version' => 'latest',
            'credentials' => ['key' => 'app', 'secret' => 'app'],
        ]);
    }

    private function createTable(DynamoDbClient $client, string $table): void
    {
        $client->createTable([
            'TableName' => $table,
            'KeySchema' => [['AttributeName' => 'id', 'KeyType' => 'HASH']],
            'AttributeDefinitions' => [['AttributeName' => 'id', 'AttributeType' => 'S']],
            'BillingMode' => 'PAY_PER_REQUEST',
        ]);
    }
}
