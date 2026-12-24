---
name: rasuvaeff-idempotency-redis
description: >-
  Store idempotency keys in Redis or Valkey with rasuvaeff/idempotency-redis —
  RedisIdempotencyStorage, IdempotencyScriptRunner, PhpRedisScriptRunner,
  PredisScriptRunner. Use when wiring, reviewing or debugging the Redis storage
  behind IdempotencyMiddleware: claim TTL, zombie fencing, eviction policy,
  unexpected reply errors, in a project that has this package installed.
---

# rasuvaeff/idempotency-redis

Redis/Valkey storage for `rasuvaeff/idempotency`. One HASH per key; `claim()`,
`store()` and `release()` are single Lua scripts, so they are atomic across
processes and hosts.

## Rules

1. **Build the runner over the application's own client.**
   `new PredisScriptRunner($predis)` or `new PhpRedisScriptRunner($redis)` —
   never open a second connection for the storage.
2. **`claimTtlSeconds` must exceed the longest handler runtime.** Past it the
   server drops the claim, a duplicate request takes the key and runs the
   handler again. The late handler's `store()` then returns `false` and the
   middleware answers 409.
3. **The claim object is the ownership proof.** `claim()` returns an
   `IdempotencyClaim` (or `null`); pass that same object to `store()` and
   `release()`. Do not cache tokens in the storage or rebuild a claim by hand.
4. **Redis must not evict these keys.** Use `maxmemory-policy noeviction` or a
   dedicated instance: an evicted hash re-opens the key and the effect runs
   twice. Prefer AOF persistence.
5. **`UnexpectedRedisReplyException` means foreign data under the prefix.**
   Something else writes to the same key space; change `keyPrefix`, do not
   catch and ignore.
6. **Yii3:** install `rasuvaeff/yii3-idempotency-redis` for the config-plugin
   wiring; this package has no configuration files.

## Canonical usage

```php
$storage = new RedisIdempotencyStorage(
    runner: new PredisScriptRunner($predis),
    clock: $clock,              // PSR-20
    keyPrefix: 'idempotency:',
    claimTtlSeconds: 3600,
);

$middleware = new IdempotencyMiddleware(
    keyExtractor: new HeaderIdempotencyKeyExtractor(),
    storage: $storage,
    responseFactory: $responseFactory,
    clock: $clock,
    scopeResolver: new RequestAttributeScopeResolver(attribute: 'user'),
);
```

## Full API

Read `vendor/rasuvaeff/idempotency-redis/llms.txt` before guessing a method name.
