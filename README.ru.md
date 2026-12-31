# rasuvaeff/idempotency-redis

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/idempotency-redis.svg?label=stable)](https://packagist.org/packages/rasuvaeff/idempotency-redis)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/idempotency-redis.svg)](https://packagist.org/packages/rasuvaeff/idempotency-redis)
[![Build](https://img.shields.io/github/actions/workflow/status/rasuvaeff/idempotency-redis/build.yml?branch=master)](https://github.com/rasuvaeff/idempotency-redis/actions)
[![Static analysis](https://img.shields.io/badge/psalm-level-1-blue)](https://psalm.dev)
[![Coverage](https://img.shields.io/badge/coverage-100%25-brightgreen)](https://github.com/rasuvaeff/idempotency-redis)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/idempotency-redis/php)](https://packagist.org/packages/rasuvaeff/idempotency-redis)
[![License](https://img.shields.io/packagist/l/rasuvaeff/idempotency-redis.svg)](https://github.com/rasuvaeff/idempotency-redis/blob/master/LICENSE.md)
[English version](README.md)

Redis-бэкенд идемпотентности без зависимости от фреймворка — хранилище для
[`rasuvaeff/idempotency`](https://github.com/rasuvaeff/idempotency)
поверх Redis/Valkey. Кросс-хостовые claim, атомарные Lua-скрипты,
ownership-токен, фенсирующий зомби-обработчики, и серверный TTL ключей вместо
сборщика мусора.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can feed to the LLM.
> Projects using the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get this package's agent skill synced into `.agents/skills/` automatically on install.

## Требования

- PHP 8.3 – 8.6
- `rasuvaeff/idempotency` ^1.0
- `psr/clock` ^1.0
- Redis-клиент, один из:
  - `ext-redis` (phpredis) → `PhpRedisScriptRunner`
  - `predis/predis` ^2.2 → `PredisScriptRunner` (чистый PHP)

Работает с Redis 4.0+ (Lua `EVAL`) и любым Valkey.

## Установка

```bash
composer require rasuvaeff/idempotency-redis
```

## Использование

```php
use Rasuvaeff\IdempotencyRedis\Redis\PredisScriptRunner;
use Rasuvaeff\IdempotencyRedis\RedisIdempotencyStorage;

$storage = new RedisIdempotencyStorage(
    runner: new PredisScriptRunner($predis), // клиент вашего приложения
    clock: $clock,                           // PSR-20
    keyPrefix: 'idempotency:',
    claimTtlSeconds: 3600,
);
```

С `ext-redis`:

```php
use Rasuvaeff\IdempotencyRedis\Redis\PhpRedisScriptRunner;

$runner = new PhpRedisScriptRunner($redis); // подключённый \Redis
```

Передайте хранилище в `IdempotencyMiddleware` из
[`rasuvaeff/idempotency`](https://github.com/rasuvaeff/idempotency#usage).

В приложении на Yii3 ставьте
[`rasuvaeff/yii3-idempotency-redis`](https://github.com/rasuvaeff/yii3-idempotency-redis):
он требует этот пакет и биндит хранилище из `params`.

### Как это работает

| Аспект | Поведение |
|---|---|
| Модель данных | Один HASH на ключ: поля claim (`fingerprint`, `claimed`, `claim_token`, `claim_deadline`) во время обработки, поля записи (`status_code`, `headers` JSON (значения в base64, если одно из них не в UTF-8), сырой `body`, `expires_at`) после сохранения |
| Атомарность | `claim()` / `store()` / `release()` — каждый ровно один Lua-скрипт: проверка и запись не перемежаются с другим клиентом |
| Владение | Случайный токен на каждый claim, возвращается внутри `IdempotencyClaim`: `store()` пишет только в переданный claim, `release()` удаляет только его. Хранилище не держит состояния запроса, поэтому один объект обслуживает одновременные запросы |
| Зомби-фенс | Обработчик, переживший TTL своего claim, не может перезаписать запись конкурента или удалить его claim — токен уже ничего не находит, а `store()` / `release()` отвечают `false` |
| Истечение | Серверный TTL ключа: claim ставит `claimTtlSeconds`, сохранённая запись — остаток record TTL. Никакого GC, никакого sweeper |
| Capabilities | Реализует `ClaimedFingerprintProvider` (422 против 409 mid-flight) и `ClaimedDeadlineProvider` (`Retry-After` на in-flight 409) из ядра |
| Кодирование body | Никакого: поля hash бинарно-безопасны, body хранится как есть |

Таблицу поведения middleware (что видит клиент) см. в
[пакете-ядре](https://github.com/rasuvaeff/idempotency#how-it-works).

### Конфигурация

| Аргумент конструктора | По умолчанию | Значение |
|---|---|---|
| `keyPrefix` | `idempotency:` | Пространство имён hash: несколько приложений могут делить один Redis |
| `claimTtlSeconds` | `3600` | Дедлайн in-flight claim. Обработчик обязан завершиться с запасом — после дедлайна ключ освобождается, и конкурент-дубликат может исполнить эффект второй раз |

## Безопасность / эксплуатация

- **`maxmemory-policy noeviction`** (или выделенный инстанс): любая политика
  `volatile-*`/`allkeys-*` может эвиктнуть hash идемпотентности и
  переоткрыть ключ — дубликат исполнит эффект второй раз. Если общий инстанс
  обязан эвиктить, `volatile-ttl` уронит короткоживущие claim первыми —
  худший возможный порядок.
- **AOF-персистентность**: рестарт со снапшота RDB (или без персистентности)
  теряет свежие claim — эффект может исполниться повторно при ретрае клиента.
  Практический компромисс — AOF `everysec`.
- **Асинхронная репликация**: failover может потерять последние claim.
- **`claimTtlSeconds` ограничивает обработчик**: он должен превышать самый
  долгий допустимый runtime обработчика, иначе поздний `store()` зомби
  фенсится (by design — два ответа не должны доставляться никогда), а
  дубликат уже исполнил эффект.

## Public API

| Класс | Описание |
|---|---|
| `RedisIdempotencyStorage` | `IdempotencyStorage` поверх Redis: атомарные Lua claim/store/release, обе capability ядра |
| `IdempotencyScriptRunner` | Интерфейс: исполняет Lua-скрипт на сервере |
| `Redis\PhpRedisScriptRunner` | Раннер поверх `ext-redis` (`\Redis`) |
| `Redis\PredisScriptRunner` | Раннер поверх `predis/predis` |
| `UnexpectedRedisReplyException` | Ответ не читается — key space пишет кто-то другой |

## Примеры

См. [examples/](examples/): подключение обоих раннеров и хранилище за
middleware.

## Разработка

```bash
composer build       # validate → normalize → require-checker → cs → psalm → test
composer test        # unit-сьют (мок раннера, Redis не нужен)
vendor/bin/testo --suite=Integration   # нужен REDIS_HOST
composer mutation    # нужен REDIS_HOST + pcov
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
