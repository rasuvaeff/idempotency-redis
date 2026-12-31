# rasuvaeff/idempotency-redis

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/idempotency-redis.svg?label=stable)](https://packagist.org/packages/rasuvaeff/idempotency-redis)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/idempotency-redis.svg)](https://packagist.org/packages/rasuvaeff/idempotency-redis)
[![Build](https://img.shields.io/github/actions/workflow/status/rasuvaeff/idempotency-redis/build.yml?branch=master)](https://github.com/rasuvaeff/idempotency-redis/actions)
[![Static analysis](https://img.shields.io/badge/psalm-level-1-blue)](https://psalm.dev)
[![Coverage](https://img.shields.io/badge/coverage-100%25-brightgreen)](https://github.com/rasuvaeff/idempotency-redis)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/idempotency-redis/php)](https://packagist.org/packages/rasuvaeff/idempotency-redis)
[![License](https://img.shields.io/packagist/l/rasuvaeff/idempotency-redis.svg)](https://github.com/rasuvaeff/idempotency-redis/blob/master/LICENSE.md)
[Русская версия](README.ru.md)

Redis-backed idempotency storage with no framework dependency — the Redis/Valkey backend for
[`rasuvaeff/idempotency`](https://github.com/rasuvaeff/idempotency).
Cross-host claims, atomic Lua scripts, an ownership token that fences zombie
handlers, and the server's own key expiry standing in for a garbage collector.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can feed to the LLM.
> Projects using the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get this package's agent skill synced into `.agents/skills/` automatically on install.

## Requirements

- PHP 8.3 – 8.6
- `rasuvaeff/idempotency` ^1.0
- `psr/clock` ^1.0
- A Redis client, either one of:
  - `ext-redis` (phpredis) → `PhpRedisScriptRunner`
  - `predis/predis` ^2.2 → `PredisScriptRunner` (pure PHP)

Works against Redis 4.0+ (Lua `EVAL`) and any Valkey.

## Installation

```bash
composer require rasuvaeff/idempotency-redis
```

## Usage

```php
use Rasuvaeff\IdempotencyRedis\Redis\PredisScriptRunner;
use Rasuvaeff\IdempotencyRedis\RedisIdempotencyStorage;

$storage = new RedisIdempotencyStorage(
    runner: new PredisScriptRunner($predis), // your application's own client
    clock: $clock,                           // PSR-20
    keyPrefix: 'idempotency:',
    claimTtlSeconds: 3600,
);
```

With `ext-redis` instead:

```php
use Rasuvaeff\IdempotencyRedis\Redis\PhpRedisScriptRunner;

$runner = new PhpRedisScriptRunner($redis); // a connected \Redis
```

Hand the storage to `IdempotencyMiddleware` from
[`rasuvaeff/idempotency`](https://github.com/rasuvaeff/idempotency#usage).

In a Yii3 application install
[`rasuvaeff/yii3-idempotency-redis`](https://github.com/rasuvaeff/yii3-idempotency-redis)
instead: it requires this package and binds the storage from `params`.

### How it works

| Aspect | Behaviour |
|---|---|
| Data model | One HASH per key: claim fields (`fingerprint`, `claimed`, `claim_token`, `claim_deadline`) while in flight, record fields (`status_code`, `headers` JSON (base64 values when one is not UTF-8), raw `body`, `expires_at`) once stored |
| Atomicity | `claim()` / `store()` / `release()` each run as exactly one Lua script — the check and the write never interleave with another client |
| Ownership | A random token per claim, returned inside `IdempotencyClaim`: `store()` writes only into the claim it is handed, `release()` deletes only that claim. The storage keeps no per-request state, so one object can serve concurrent requests |
| Zombie fence | A handler that outlives its claim TTL cannot overwrite a competitor's newer record or delete their claim — the token matches nothing, and `store()` / `release()` answer `false` |
| Expiry | The server's own key TTL: a claim sets it to `claimTtlSeconds`, a stored record to the remaining record TTL. No GC, no sweeper job |
| Capabilities | Implements `ClaimedFingerprintProvider` (422 vs 409 mid-flight) and `ClaimedDeadlineProvider` (`Retry-After` on the in-flight 409) from the core |
| Body encoding | None: Redis hash fields are binary-safe, the body is stored verbatim |

The middleware's behaviour table (what the client sees) lives in the
[core package](https://github.com/rasuvaeff/idempotency#how-it-works).

### Configuration

| Constructor argument | Default | Meaning |
|---|---|---|
| `keyPrefix` | `idempotency:` | Namespaces the hashes, so several applications can share one Redis |
| `claimTtlSeconds` | `3600` | Deadline for an in-flight claim. A handler must finish well within it — past it the key frees and a concurrent duplicate may run the effect a second time |

## Security / operations

- **`maxmemory-policy noeviction`** (or a dedicated instance): any `volatile-*`
  or `allkeys-*` policy may evict an idempotency hash, which re-opens the key —
  a duplicate then executes the effect a second time. If a shared instance
  must evict, `volatile-ttl` drops the short-lived claims first, which is the
  worst possible order here.
- **AOF persistence**: a restart from an RDB snapshot (or no persistence)
  loses recent claims — the effect may re-run for a client that retries. AOF
  `everysec` is the practical compromise.
- **Asynchronous replication**: a failover can lose the latest claims.
- **`claimTtlSeconds` bounds your handler**: it must exceed the longest
  handler runtime you tolerate, or a zombie handler's late `store()` is fenced
  out (by design — both responses must never be delivered) and the duplicate
  already ran the effect.

## Public API

| Class | Description |
|---|---|
| `RedisIdempotencyStorage` | `IdempotencyStorage` over Redis: atomic Lua claim/store/release, both core capabilities implemented |
| `IdempotencyScriptRunner` | Interface: runs a Lua script on the server |
| `Redis\PhpRedisScriptRunner` | Runner over `ext-redis` (`\Redis`) |
| `Redis\PredisScriptRunner` | Runner over `predis/predis` |
| `UnexpectedRedisReplyException` | Thrown when a reply cannot be read back — the key space is being written by something else |

## Examples

See [examples/](examples/): wiring both runners, and the storage behind the
middleware.

## Development

```bash
composer build       # validate → normalize → require-checker → cs → psalm → test
composer test        # unit suite (mocked runner, no Redis needed)
vendor/bin/testo --suite=Integration   # needs REDIS_HOST
composer mutation    # needs REDIS_HOST + pcov
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
