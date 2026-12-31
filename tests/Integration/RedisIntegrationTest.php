<?php

declare(strict_types=1);

namespace Rasuvaeff\IdempotencyRedis\Tests\Integration;

use Predis\Client;
use Rasuvaeff\Idempotency\IdempotencyClaim;
use Rasuvaeff\Idempotency\IdempotencyFingerprint;
use Rasuvaeff\Idempotency\IdempotencyKey;
use Rasuvaeff\Idempotency\IdempotencyRecord;
use Rasuvaeff\Idempotency\IdempotencyResponse;
use Rasuvaeff\IdempotencyRedis\Redis\PredisScriptRunner;
use Rasuvaeff\IdempotencyRedis\RedisIdempotencyStorage;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * The Lua scripts' real semantics, against a running Redis: the unit suite
 * mocks the runner, so only this suite can prove the scripts themselves.
 *
 * Skipped unless REDIS_HOST is set (the CI coverage/mutation job runs it with
 * a service container; `composer build` never does).
 */
#[Test]
#[Covers(RedisIdempotencyStorage::class)]
final class RedisIntegrationTest
{
    private const string FINGERPRINT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string OTHER_FINGERPRINT = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private Client $client;

    private RedisIdempotencyStorage $storage;

    private SystemClock $clock;

    private string $prefix;

    #[BeforeTest]
    public function setUp(): void
    {
        $host = getenv('REDIS_HOST');

        if ($host === false || $host === '') {
            return;
        }

        $port = (string) (getenv('REDIS_PORT') ?: '6379');
        $this->client = new Client(['host' => $host, 'port' => $port]);
        $this->clock = new SystemClock();
        $this->prefix = 'test-idem:' . bin2hex(random_bytes(4)) . ':';
        $this->storage = new RedisIdempotencyStorage(
            runner: new PredisScriptRunner($this->client),
            clock: $this->clock,
            keyPrefix: $this->prefix,
        );
    }

    public function fullClaimStoreLoadCycle(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('cycle');

        $claim = $this->claimed($this->storage, $key);
        Assert::null($this->storage->load($key));

        $this->storage->store($claim, $this->record($key, body: "created \x00\x01 binary", expiresIn: 600));

        $loaded = $this->storage->load($key);

        Assert::notNull($loaded);
        Assert::same($loaded->response->statusCode, 201);
        Assert::same($loaded->response->headers, ['X-Resource-Id' => ['42']]);
        Assert::same($loaded->response->body, "created \x00\x01 binary");
        Assert::same($loaded->fingerprint->hash, self::FINGERPRINT);
    }

    public function anExpiredRecordTheServerStillHoldsFreesTheKey(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('expired');
        // already expired: the hash stays for the shortest TTL, one second
        $this->storage->store($this->claimed($this->storage, $key), $this->record($key, expiresIn: -5));

        Assert::null($this->storage->load($key));
        Assert::instanceOf($this->storage->claim($key, $this->fingerprint()), IdempotencyClaim::class);
        // the new claim is a claim, not a mix with the record it replaced
        Assert::null($this->storage->load($key));
        Assert::notNull($this->storage->claimedDeadline($key));
        Assert::null($this->storage->claim($key, $this->fingerprint()));
    }

    public function onlyOneOfTwoCompetingClaimsWins(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('compete');
        $competitor = $this->secondInstance();

        $this->claimed($this->storage, $key);
        Assert::null($competitor->claim($key, $this->fingerprint()));
    }

    public function claimCapabilitiesAnswerWhileInFlight(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('capabilities');
        $this->claimed($this->storage, $key);

        $claimedFingerprint = $this->storage->claimedFingerprint($key);
        $deadline = $this->storage->claimedDeadline($key);

        Assert::notNull($claimedFingerprint);
        Assert::same($claimedFingerprint->hash, self::FINGERPRINT);

        Assert::notNull($deadline);
        Assert::true($deadline->getTimestamp() > $this->clock->now()->getTimestamp());
        Assert::true($deadline->getTimestamp() <= $this->clock->now()->getTimestamp() + 3600);
    }

    public function capabilitiesAnswerNullAfterStore(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('stored');
        $claim = $this->claimed($this->storage, $key);
        $this->storage->store($claim, $this->record($key, expiresIn: 600));

        Assert::null($this->storage->claimedFingerprint($key));
        Assert::null($this->storage->claimedDeadline($key));
    }

    public function releaseFreesTheKeyForASecondClaim(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('release');
        $claim = $this->claimed($this->storage, $key);
        $this->storage->release($claim);

        Assert::null($this->storage->claimedFingerprint($key));
        $this->claimed($this->storage, $key);
    }

    public function expiredClaimFreesTheKeyWithoutAnyoneReleasing(): void
    {
        if (!$this->ready()) {
            return;
        }

        $storage = new RedisIdempotencyStorage(
            runner: new PredisScriptRunner($this->client),
            clock: $this->clock,
            keyPrefix: 'test-idem-ttl:',
            claimTtlSeconds: 1,
        );
        $key = $this->key('ttl');

        $this->claimed($storage, $key);

        sleep(2);

        Assert::null($storage->claimedFingerprint($key));
        $this->claimed($storage, $key);
    }

    public function aZombieStoreCannotOverwriteACompetitorsRecord(): void
    {
        if (!$this->ready()) {
            return;
        }

        $storage = new RedisIdempotencyStorage(
            runner: new PredisScriptRunner($this->client),
            clock: $this->clock,
            keyPrefix: 'test-idem-zombie:',
            claimTtlSeconds: 1,
        );
        $zombie = $this->key('zombie');

        // the zombie takes the claim and "hangs" past its TTL
        $late = $this->claimed($storage, $zombie);

        sleep(2);

        // a competitor claims the freed key and stores its record
        $competitor = new RedisIdempotencyStorage(
            runner: new PredisScriptRunner($this->client),
            clock: $this->clock,
            keyPrefix: 'test-idem-zombie:',
            claimTtlSeconds: 3600,
        );
        $owner = $this->claimed($competitor, $zombie);
        Assert::true($competitor->store($owner, $this->record($zombie, body: 'competitor', expiresIn: 600)));

        // the zombie wakes up and tries to store its own answer
        Assert::false($storage->store($late, $this->record($zombie, body: 'zombie', expiresIn: 600)));

        $loaded = $competitor->load($zombie);

        Assert::notNull($loaded);
        Assert::same($loaded->response->body, 'competitor');
    }

    public function aZombieReleaseCannotDeleteACompetitorsClaim(): void
    {
        if (!$this->ready()) {
            return;
        }

        $storage = new RedisIdempotencyStorage(
            runner: new PredisScriptRunner($this->client),
            clock: $this->clock,
            keyPrefix: 'test-idem-zrel:',
            claimTtlSeconds: 1,
        );
        $zombie = $this->key('zombie-release');

        $late = $this->claimed($storage, $zombie);

        sleep(2);

        $competitor = new RedisIdempotencyStorage(
            runner: new PredisScriptRunner($this->client),
            clock: $this->clock,
            keyPrefix: 'test-idem-zrel:',
            claimTtlSeconds: 3600,
        );
        $this->claimed($competitor, $zombie);

        // the zombie's late release must not delete the competitor's claim
        Assert::false($storage->release($late));

        Assert::notNull($competitor->claimedFingerprint($zombie));
        Assert::same($competitor->claimedFingerprint($zombie)?->hash, self::FINGERPRINT);
    }

    public function fingerprintsSurviveARoundTripForAnyKey(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('round-trip.' . bin2hex(random_bytes(4)));

        $claim = $this->claimed($this->storage, $key);
        $this->storage->store($claim, $this->record($key, expiresIn: 600));

        $loaded = $this->storage->load($key);

        Assert::notNull($loaded);
        Assert::true($loaded->fingerprint->equals($this->fingerprint()));
        Assert::false($loaded->fingerprint->equals($this->fingerprint(self::OTHER_FINGERPRINT)));
    }

    /**
     * A Post/Redirect/Get outcome: since the core's `cacheableRedirectStatuses`
     * (2.3.0) a `303 See Other` snapshot is stored like a success, and the hash
     * must round-trip with its status and the `Location` header intact — the
     * Lua scripts persist any status and never have, but this pins the PRG
     * shape the core now relies on (rasuvaeff/yii3-idempotency#35).
     */
    public function aSeeOtherSnapshotRoundTripsWithItsLocationHeader(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('prg-303');

        $claim = $this->claimed($this->storage, $key);
        $this->storage->store($claim, IdempotencyRecord::restore(
            key: $key,
            fingerprint: $this->fingerprint(),
            response: new IdempotencyResponse(
                statusCode: 303,
                headers: ['Location' => ['/guestbook?page=3']],
                body: '',
            ),
            expiresAt: $this->clock->now()->modify('+600 seconds'),
        ));

        $loaded = $this->storage->load($key);

        Assert::notNull($loaded);
        Assert::same($loaded->response->statusCode, 303);
        Assert::same($loaded->response->headers, ['Location' => ['/guestbook?page=3']]);
        Assert::same($loaded->response->body, '');
    }

    public function oneStorageObjectServingBothRequestsStillFencesTheLateOne(): void
    {
        if (!$this->ready()) {
            return;
        }

        // Swoole, ReactPHP, fibers: one storage object, two requests under one
        // key. The token travels in the claim, so the second claim cannot
        // replace what the first request will present.
        $key = $this->key('shared');

        $late = $this->claimed($this->storage, $key);
        $this->client->del($this->prefix . $key->value);
        $owner = $this->claimed($this->storage, $key);

        Assert::false($this->storage->store($late, $this->record($key, body: 'late', expiresIn: 600)));
        Assert::false($this->storage->release($late));
        Assert::notNull($this->storage->claimedFingerprint($key));
        Assert::true($this->storage->store($owner, $this->record($key, body: 'owner', expiresIn: 600)));
        Assert::same($this->storage->load($key)?->response->body, 'owner');
    }

    public function aStoreAfterItsClaimExpiredLandsOnAFreeKey(): void
    {
        if (!$this->ready()) {
            return;
        }

        $key = $this->key('free');
        $claim = $this->claimed($this->storage, $key);
        // what the server does on its own when the claim TTL runs out
        $this->client->del($this->prefix . $key->value);

        Assert::true($this->storage->store($claim, $this->record($key, body: 'late but alone', expiresIn: 600)));
        Assert::same($this->storage->load($key)?->response->body, 'late but alone');
    }

    public function aReleasedClaimCannotBeReleasedTwice(): void
    {
        if (!$this->ready()) {
            return;
        }

        $claim = $this->claimed($this->storage, $this->key('twice'));

        Assert::true($this->storage->release($claim));
        Assert::false($this->storage->release($claim));
    }

    private function claimed(RedisIdempotencyStorage $storage, IdempotencyKey $key): IdempotencyClaim
    {
        $claim = $storage->claim($key, $this->fingerprint());
        Assert::instanceOf($claim, IdempotencyClaim::class);

        return $claim;
    }

    private function ready(): bool
    {
        // setUp() leaves the storage unset when REDIS_HOST is absent — the
        // suite's skip.
        return isset($this->storage);
    }

    private function secondInstance(): RedisIdempotencyStorage
    {
        // the same prefix: a competitor is another process, not another keyspace
        return new RedisIdempotencyStorage(
            runner: new PredisScriptRunner($this->client),
            clock: $this->clock,
            keyPrefix: $this->prefix,
        );
    }

    private function key(string $name): IdempotencyKey
    {
        return new IdempotencyKey($name . '-' . bin2hex(random_bytes(6)));
    }

    private function fingerprint(string $hash = self::FINGERPRINT): IdempotencyFingerprint
    {
        return new IdempotencyFingerprint($hash);
    }

    private function record(IdempotencyKey $key, string $body = 'created', int $expiresIn = 600): IdempotencyRecord
    {
        return IdempotencyRecord::restore(
            key: $key,
            fingerprint: $this->fingerprint(),
            response: new IdempotencyResponse(
                statusCode: 201,
                headers: ['X-Resource-Id' => ['42']],
                body: $body,
            ),
            expiresAt: $this->clock->now()->modify(sprintf('%+d seconds', $expiresIn)),
        );
    }
}
