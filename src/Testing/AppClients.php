<?php

declare(strict_types=1);

namespace Dynoxide\Laravel\Testing;

use Aws\AwsClient;
use Aws\DynamoDb\DynamoDbClient;
use Aws\DynamoDbStreams\DynamoDbStreamsClient;
use Aws\Sdk;
use Dynoxide\Laravel\Exception\ConfigException;
use Dynoxide\Server;
use Illuminate\Contracts\Foundation\Application;
use Mockery\MockInterface;
use Psr\Http\Message\UriInterface;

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
            return $client->copy(array_fill_keys(self::SDK_SECTIONS, self::config($server)));
        }
        if ($client instanceof DynamoDbClient || $client instanceof DynamoDbStreamsClient) {
            $class = $client::class;

            return new $class(self::config($server));
        }

        return $client;
    }

    /**
     * The server's settings, and the timeouts the trait's own client uses,
     * so a server that stops answering fails the test rather than hanging
     * it. The app's own http and retries settings can't be read back from a
     * client, so they aren't kept.
     *
     * @return array<string, mixed>
     */
    private static function config(Server $server): array
    {
        return $server->clientConfig() + ['http' => ['connect_timeout' => 2, 'timeout' => 30]];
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
            if (self::normalise($endpoint) === self::normalise($server->endpoint)) {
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
        if ($client instanceof MockInterface) {
            return true;
        }

        return !$client instanceof AwsClient && !$client instanceof Sdk;
    }

    /**
     * The scheme, host, port and path, with the scheme's default port filled
     * in and any trailing slash dropped, so equal endpoints written
     * differently compare equal.
     */
    private static function normalise(UriInterface|string $endpoint): string
    {
        $parts = parse_url((string) $endpoint);
        if ($parts === false || !isset($parts['host'])) {
            return (string) $endpoint;
        }
        $scheme = strtolower($parts['scheme'] ?? 'http');
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return sprintf('%s://%s:%d%s', $scheme, strtolower($parts['host']), $port, rtrim($parts['path'] ?? '', '/'));
    }
}
