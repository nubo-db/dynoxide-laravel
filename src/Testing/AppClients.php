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
        foreach (self::ABSTRACTS as $abstract) {
            if ($app->bound($abstract)) {
                $app->extend($abstract, static fn (mixed $client): mixed => self::replace($client, $server));
            }
        }
    }

    /**
     * Checks the clients boot() resolved now, and each DynamoDB client the
     * container builds from here on before it's handed out, so a client
     * pointed elsewhere fails the test before its first call.
     *
     * @throws ConfigException when a resolved client points elsewhere
     */
    public static function guard(Application $app, Server $server): void
    {
        foreach (self::ABSTRACTS as $abstract) {
            $app->afterResolving($abstract, static function (mixed $client) use ($abstract, $server): void {
                self::check($abstract, $client, $server);
            });
            if ($app->resolved($abstract) && $app->bound($abstract)) {
                self::check($abstract, $app->make($abstract), $server);
            }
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

            return new $class(TableSet::clientConfig($server) + ['service' => $service, 'exception_class' => $exception]);
        }

        return $client;
    }

    /**
     * @throws ConfigException
     */
    private static function check(string $abstract, mixed $client, Server $server): void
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

            throw new ConfigException(sprintf(
                "The app's %s points at %s, but the tests' Dynoxide server is at %s, so %s would read and write "
                . 'somewhere other than Dynoxide. The UsesDynoxide trait points %s at the server unless the test case opts '
                . 'out with dynoxideReplacesClients(). Remove that, or build the client from '
                . 'dynoxideServer()->clientConfig().',
                $abstract === Sdk::class ? 'Aws\Sdk (' . $which . ')' : $abstract,
                $endpoint,
                $server->endpoint,
                $abstract === Sdk::class ? $which : 'it',
                implode(', ', self::ABSTRACTS),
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
