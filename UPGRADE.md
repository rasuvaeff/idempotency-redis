# Upgrade guide

## 0.1 → 0.2

The core is now `rasuvaeff/idempotency` ^1.0; take both in one command:

```bash
composer require -W rasuvaeff/idempotency:^1.0 rasuvaeff/idempotency-redis:^0.2
```

Nothing changes in Redis: the hash layout, the Lua scripts and the key prefix
are the same, and a rolling deploy may run both versions against one server.
What changed in the middleware is in UPGRADE.md of the core.

## From `rasuvaeff/yii3-idempotency-redis` 1.0.1 to `rasuvaeff/idempotency-redis`

1. **Yii3 application:** raise `rasuvaeff/yii3-idempotency-redis` to `^2.0` together with `rasuvaeff/yii3-idempotency` `^3.0`. It requires this package; the `params` key `rasuvaeff/yii3-idempotency-redis` does not change.
2. **Any other application:** `composer remove rasuvaeff/yii3-idempotency-redis`, then `composer require rasuvaeff/idempotency-redis`.
3. Replace the namespaces. There are no class aliases.

| Before | After |
|---|---|
| `Rasuvaeff\Yii3IdempotencyRedis\*` | `Rasuvaeff\IdempotencyRedis\*` |
| `Rasuvaeff\Yii3Idempotency\*` | `Rasuvaeff\Idempotency\*` |

No data migration: the hash layout, the Lua scripts and the key prefix are the same. Claims and records written before the upgrade are honoured after it, and a rolling deploy may run both versions against one Redis.

If you call the storage directly, see the storage contract section of the `rasuvaeff/idempotency` upgrade guide: `claim()` returns a claim object, `store()` and `release()` take it and return `bool`.
