<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Testing;

use Aws\AwsClient;
use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDb\Exception\DynamoDbException;
use Aws\DynamoDbStreams\DynamoDbStreamsClient;
use Aws\DynamoDbStreams\Exception\DynamoDbStreamsException;
use Aws\Sdk;
use Dynoxide\Laravel\Exception\ConfigException;
use Dynoxide\Server;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriNormalizer;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Application as FoundationApplication;
use Illuminate\Support\Facades\Facade;
use Mockery\MockInterface;
use PHPUnit\Framework\MockObject\Stub;

/**
 * The DynamoDB clients an app binds in its own container: pointing them at
 * the server, and refusing any that point somewhere else.
 *
 * @internal The UsesDynoxide trait is the API.
 */
final class AppClients
{
    /** The abstracts whose bindings are replaced and guarded. */
    private const ABSTRACTS = [DynamoDbClient::class, DynamoDbStreamsClient::class, Sdk::class];

    /** The Sdk sections the server's settings go in, so S3 and the rest keep theirs. */
    private const SDK_SECTIONS = ['DynamoDb', 'DynamoDbStreams'];

    /**
     * Has the container hand out clients pointed at the server for each
     * abstract the app binds. An instance boot() already resolved is
     * replaced in place, and every later resolution is replaced too.
     * Nothing is bound that the app didn't bind.
     */
    public static function pointAt(Application $app, Server $server): void
    {
        if (!self::bindsAny($app)) {
            return;
        }
        foreach (self::ABSTRACTS as $abstract) {
            // A deferred provider's alias doesn't exist until it's loaded, and
            // an extender stored before that sits under a name nothing
            // resolves.
            if ($app instanceof FoundationApplication && $app->isDeferredService($abstract)) {
                $app->loadDeferredProvider($abstract);
            }
            if ($app->bound($abstract)) {
                $app->extend($abstract, static fn (mixed $client): mixed => self::replace($client, $server));
            }
        }
        // A facade boot() used holds the client it was given then, not the
        // replacement the container now has.
        Facade::clearResolvedInstances();
    }

    /**
     * Checks the DynamoDB clients the container already holds, under any
     * name, and each one it builds from here on before it's handed out, so
     * a client pointed elsewhere fails the test before its first call.
     *
     * @param bool $replacesClients whether the test case lets pointAt()
     *        replace the app's clients, which decides what the error advises
     * @throws ConfigException when a resolved client points elsewhere
     */
    public static function guard(Application $app, Server $server, bool $replacesClients = true): void
    {
        // One callback for every resolution, matched by type here: one
        // registered for an abstract is filed under its alias, which nothing
        // of another name matches.
        $app->afterResolving(static function (mixed $client) use ($app, $server, $replacesClients): void {
            if (!$client instanceof DynamoDbClient && !$client instanceof DynamoDbStreamsClient && !$client instanceof Sdk) {
                return;
            }
            try {
                self::check(self::nameOf($app, $client), $client, $server, $replacesClients);
            } catch (\Throwable $e) {
                // A shared client is cached before this runs, so it would be
                // handed out unchecked next time.
                self::forget($app, $client);

                throw $e;
            }
        });
        foreach (self::ABSTRACTS as $abstract) {
            // A non-shared binding boot() resolved is built again here, and
            // the callback above checks it.
            if ($app->resolved($abstract) && $app->bound($abstract)) {
                $app->make($abstract);
            }
        }
        foreach (self::instances($app) as $name => $client) {
            self::check($name, $client, $server, $replacesClients);
        }
    }

    /**
     * Whether the app binds a DynamoDB client of its own, which counts as
     * using DynamoDB.
     */
    public static function bindsAny(Application $app): bool
    {
        foreach (self::ABSTRACTS as $abstract) {
            if ($app->bound($abstract)) {
                return true;
            }
        }

        return false;
    }

    private static function replace(mixed $client, Server $server): mixed
    {
        if (self::isDouble($client)) {
            return $client;
        }
        if ($client instanceof Sdk) {
            // An Sdk merges its top-level settings into each section, so a
            // profile, FIPS or dual-stack setting there would reach DynamoDB
            // and refuse the server's endpoint or credentials.
            $section = TableSet::clientConfig($server) + ['profile' => null, 'use_fips_endpoint' => false, 'use_dual_stack_endpoint' => false];

            return $client->copy(array_fill_keys(self::SDK_SECTIONS, $section));
        }
        if ($client instanceof DynamoDbClient || $client instanceof DynamoDbStreamsClient) {
            // The SDK works out the service from the class name, which an
            // app's own subclass doesn't follow, so name it here.
            [$service, $exception] = $client instanceof DynamoDbClient
                ? ['dynamodb', DynamoDbException::class]
                : ['streams.dynamodb', DynamoDbStreamsException::class];
            $class = $client::class;
            if (!self::takesSettingsAlone($class)) {
                throw new ConfigException(sprintf(
                    "The app's DynamoDB client is a %s, whose constructor takes more than the SDK's settings, so the "
                    . 'UsesDynoxide trait can\'t rebuild it pointed at the server. Return false from '
                    . 'dynoxideReplacesClients() and build it from dynoxideServer()->clientConfig() in the test.',
                    $class,
                ));
            }

            return new $class(TableSet::clientConfig($server) + ['service' => $service, 'exception_class' => $exception]);
        }

        return $client;
    }

    /**
     * Whether the class can be built from the settings array alone, as the
     * SDK's own clients are.
     *
     * @param class-string $class
     */
    private static function takesSettingsAlone(string $class): bool
    {
        $constructor = (new \ReflectionClass($class))->getConstructor();
        if ($constructor === null || $constructor->getDeclaringClass()->getName() === AwsClient::class) {
            return true;
        }
        $first = $constructor->getParameters()[0] ?? null;
        $type = $first?->getType();

        return $first !== null
            && $constructor->getNumberOfRequiredParameters() <= 1
            && ($type === null || ($type instanceof \ReflectionNamedType && $type->getName() === 'array'));
    }

    /**
     * The objects the container holds, by the name they're held under. The
     * container has no public way to list them.
     *
     * @return array<string, mixed>
     */
    private static function instances(Application $app): array
    {
        /** @var array<string, mixed> */
        return (fn (): array => $this->instances)->call($app);
    }

    /**
     * The name the container holds the client under, for the error. The
     * container doesn't say which name it was resolving, and a non-shared
     * client isn't held, so that one is described by its class.
     */
    private static function nameOf(Application $app, object $client): string
    {
        $name = array_search($client, self::instances($app), true);

        return is_string($name) ? $name : $client::class . ' that the container built';
    }

    /**
     * Drops the client from every name the container holds it under, and
     * from the facades, so the next resolution builds it again and checks
     * it.
     */
    private static function forget(Application $app, mixed $client): void
    {
        foreach (self::instances($app) as $name => $instance) {
            if ($instance === $client) {
                $app->forgetInstance($name);
            }
        }
        Facade::clearResolvedInstances();
    }

    /**
     * @throws ConfigException
     */
    private static function check(string $name, mixed $client, Server $server, bool $replacesClients): void
    {
        if (self::isDouble($client)) {
            return;
        }
        $endpoints = match (true) {
            $client instanceof Sdk => [
                'its DynamoDB client' => $client->createDynamoDb()->getEndpoint(),
                'its DynamoDB Streams client' => $client->createDynamoDbStreams()->getEndpoint(),
            ],
            $client instanceof DynamoDbClient, $client instanceof DynamoDbStreamsClient => ['it' => $client->getEndpoint()],
            default => [],
        };

        foreach ($endpoints as $which => $endpoint) {
            if (UriNormalizer::isEquivalent($endpoint, new Uri($server->endpoint))) {
                continue;
            }

            // With the replacement on, anything bound as one of these already
            // points at the server, so a client refused here is bound some
            // other way. With it off, it may be either.
            $advice = $replacesClients
                ? 'The UsesDynoxide trait points only the clients bound as %4$s at the server. Bind it as one of '
                    . 'those, or build it from dynoxideServer()->clientConfig().'
                : 'The UsesDynoxide trait points the clients bound as %4$s at the server, but this test case opts out '
                    . 'with dynoxideReplacesClients(). Bind it as one of those and remove the opt-out, or build it from '
                    . 'dynoxideServer()->clientConfig().';

            throw new ConfigException(sprintf(
                "The app's %1\$s points at %2\$s, but the tests' Dynoxide server is at %3\$s, so %5\$s would read and "
                . 'write somewhere other than Dynoxide. ' . $advice,
                $client instanceof Sdk ? $name . ' (' . $which . ')' : $name,
                $endpoint,
                $server->endpoint,
                implode(', ', self::ABSTRACTS),
                $client instanceof Sdk ? $which : 'it',
            ));
        }
    }

    /**
     * A test double stands in for a client and reaches nothing, so there's
     * nothing to point at the server or to check.
     */
    private static function isDouble(mixed $client): bool
    {
        if ($client instanceof MockInterface || $client instanceof Stub) {
            return true;
        }

        return !$client instanceof AwsClient && !$client instanceof Sdk;
    }

}
