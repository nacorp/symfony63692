- **Introduced by:** [symfony/symfony#63692](https://github.com/symfony/symfony/pull/63692)
- **Affected versions:** `symfony/http-client >= 7.4.8` (and `8.0.x`)
- **Last good version:** `symfony/http-client <= 7.4.7`
- **Dependencies:** only `symfony/http-client`. No network, no Mercure hub, no cURL — it uses `MockHttpClient`.

## What it does

The reproducer simulates a long-lived Server-Sent Events stream that drops mid-way:

1. **Request #1** delivers one SSE event, then throws a (non-timeout) `TransportException`
   — i.e. the connection is dropped. This is what makes `EventSourceHttpClient` reconnect
   via `AsyncContext::replaceRequest()`.
2. **Request #2** is the reconnected stream. Its **first** chunk is where the crash happens:
   the SSE closure now yields a second `isFirst()` chunk, and `AsyncResponse::openBuffer()`
   refuses it because the internal `shouldBuffer` flag is single-use.

This mirrors a very common real-world situation: any persistent SSE/Mercure subscriber will
hit the bug on its first network drop or its first idle-timeout-driven reconnect.

## Requirements

- PHP 8.2+ (this repo is pinned to 8.5 via `.php-version`, but any 8.2+ works)
- [Composer](https://getcomposer.org/)

## Install & run

```bash
composer install
php reproducer.php
```

### Expected output on an affected version (>= 7.4.8)

```
event #1: id=1 data={"n":1}
PHP Fatal error:  Uncaught LogicException: A chunk passthru cannot yield more than
one "isFirst()" chunk. in .../Response/AsyncResponse.php:472
```

(exit code 255)

### Expected output on a fixed version (<= 7.4.7)

```
event #1: id=1 data={"n":1}
event #2: id=2 data={"n":2}
OK: both events received across a reconnect, no crash
```

## Confirming it is the version that matters

Downgrade the dependency and the crash disappears:

```bash
composer require symfony/http-client:7.4.7
php reproducer.php        # prints event #1, event #2, OK

composer require symfony/http-client:7.4.8
php reproducer.php        # crashes with the LogicException
```

## Root cause

The regression is a single line in `EventSourceHttpClient::request()`. In `7.4.7` the
SSE closure only re-yielded the first chunk when it was **not** a reconnect:

```php
if (null === $lastError) {
    yield $chunk;
}
```

`#63692` made that `yield $chunk;` unconditional. On a reconnect, `$lastError` is non-null,
so the reconnected stream's `isFirst()` chunk is now propagated back into the
`AsyncResponse` buffering machinery — whose `shouldBuffer` flag was already consumed by
request #1's first chunk. The second `openBuffer()` call therefore throws.
