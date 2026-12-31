# Changelog

## 0.2.1 — 2026-12-31

- **Fixed:** a response with a header value that is not UTF-8, such as a file name in Latin-1, was never stored, and once the claim expired a retry ran the handler again. Such headers are stored as base64 and replayed byte for byte. Hashes with other headers look as before; a version older than this one cannot read the new ones (#5).
- **Fixed:** with a Predis client built with `exceptions => false` the fallback to `EVAL` never ran, and every request failed until something else had loaded the scripts (#5).
- **Fixed:** a record past its `expiresAt` was still returned by `load()` for up to a second. It is absent now, and `claim()` takes the key (#5).
- **Fixed:** `claimedDeadline()` read a deadline that is not a number as 1970; it throws `UnexpectedRedisReplyException` (#5).
- Documentation: the scripts need Redis 4.0, not 2.6: they call `HSET` with several fields.

## 0.2.0 — 2026-12-25

See UPGRADE.md.

- **Breaking: needs `rasuvaeff/idempotency` ^1.0.** The storage contract, the hash layout and the Lua scripts are unchanged.
- A row whose fingerprint is empty is reported as `UnexpectedRedisReplyException`, like any other corrupted row. The core now refuses an empty fingerprint, and its exception would have surfaced instead.

## 0.1.0 — 2026-12-24

- First release under the new name. This is the storage of `rasuvaeff/yii3-idempotency-redis` 1.0.1 moved to `rasuvaeff/idempotency-redis`: it never depended on Yii. The namespace is `Rasuvaeff\IdempotencyRedis` (was `Rasuvaeff\Yii3IdempotencyRedis`), it requires `rasuvaeff/idempotency` ^0.1, and it ships no configuration files — the Yii3 wiring stays in `rasuvaeff/yii3-idempotency-redis` 2.0, which now requires this package. The Lua scripts, the hash fields and the key prefix are unchanged: hashes written by 1.0.1 are read by this version and the other way round. The package declares a `conflict` with `rasuvaeff/yii3-idempotency-redis` below 2.0. See `UPGRADE.md`. The history up to 1.0.1 stays in the [yii3-idempotency-redis changelog](https://github.com/rasuvaeff/yii3-idempotency-redis/blob/master/CHANGELOG.md).
- **Breaking: the storage follows the claim-receipt contract of `rasuvaeff/idempotency`.** `claim()` returns `?IdempotencyClaim` with the random token inside, `store($claim, $record)` and `release($claim)` return `bool`. The token is no longer remembered inside the storage object (`ClaimTokens` and its 1024-entry map are gone): when one storage object served two requests under one key, the second claim replaced the first one's token, and a handler that outlived its claim TTL could overwrite the claim that had taken the key over. A fenced-out write is now reported as `false` instead of being a silent loss.
