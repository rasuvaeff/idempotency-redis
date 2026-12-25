# Changelog

## 0.2.0 — 2026-12-25

See UPGRADE.md.

- **Breaking: needs `rasuvaeff/idempotency` ^1.0.** The storage contract, the hash layout and the Lua scripts are unchanged.
- A row whose fingerprint is empty is reported as `UnexpectedRedisReplyException`, like any other corrupted row. The core now refuses an empty fingerprint, and its exception would have surfaced instead.

## 0.1.0 — 2026-12-24

- First release under the new name. This is the storage of `rasuvaeff/yii3-idempotency-redis` 1.0.1 moved to `rasuvaeff/idempotency-redis`: it never depended on Yii. The namespace is `Rasuvaeff\IdempotencyRedis` (was `Rasuvaeff\Yii3IdempotencyRedis`), it requires `rasuvaeff/idempotency` ^0.1, and it ships no configuration files — the Yii3 wiring stays in `rasuvaeff/yii3-idempotency-redis` 2.0, which now requires this package. The Lua scripts, the hash fields and the key prefix are unchanged: hashes written by 1.0.1 are read by this version and the other way round. The package declares a `conflict` with `rasuvaeff/yii3-idempotency-redis` below 2.0. See `UPGRADE.md`. The history up to 1.0.1 stays in the [yii3-idempotency-redis changelog](https://github.com/rasuvaeff/yii3-idempotency-redis/blob/master/CHANGELOG.md).
- **Breaking: the storage follows the claim-receipt contract of `rasuvaeff/idempotency`.** `claim()` returns `?IdempotencyClaim` with the random token inside, `store($claim, $record)` and `release($claim)` return `bool`. The token is no longer remembered inside the storage object (`ClaimTokens` and its 1024-entry map are gone): when one storage object served two requests under one key, the second claim replaced the first one's token, and a handler that outlived its claim TTL could overwrite the claim that had taken the key over. A fenced-out write is now reported as `false` instead of being a silent loss.
