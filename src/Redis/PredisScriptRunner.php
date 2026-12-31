<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyRedis\Redis;

use Predis\ClientInterface;
use Predis\Response\ErrorInterface;
use Predis\Response\ServerException;
use Rasuvaeff\IdempotencyRedis\IdempotencyScriptRunner;

/**
 * predis-backed {@see IdempotencyScriptRunner}.
 *
 * Sends EVALSHA first so the (constant) script body is not re-transmitted and
 * re-hashed by Redis on every call; falls back to EVAL once per script cache
 * miss (NOSCRIPT), which also loads the script into the cache.
 *
 * @api
 */
final readonly class PredisScriptRunner implements IdempotencyScriptRunner
{
    public function __construct(
        private ClientInterface $client,
    ) {}

    #[\Override]
    public function run(string $script, array $keys, array $args): mixed
    {
        // createCommand/executeCommand are real ClientInterface methods; the
        // magic eval()/evalsha() @method annotations are not resolvable by
        // psalm across every supported predis release.
        try {
            return $this->execute('EVALSHA', [sha1($script), count($keys), ...$keys, ...$args]);
        } catch (ServerException $e) {
            if ($e->getErrorType() !== 'NOSCRIPT') {
                throw $e;
            }

            return $this->execute('EVAL', [$script, count($keys), ...$keys, ...$args]);
        }
    }

    /**
     * A client built with `exceptions => false` returns the error of the server
     * instead of throwing it.
     *
     * @param list<string|int> $arguments
     */
    private function execute(string $command, array $arguments): mixed
    {
        /** @var mixed $reply */
        $reply = $this->client->executeCommand($this->client->createCommand($command, $arguments));

        if ($reply instanceof ErrorInterface) {
            throw new ServerException($reply->getMessage());
        }

        return $reply;
    }
}
