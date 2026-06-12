<?php

declare(strict_types=1);

/*
 * Minimal, deterministic reproduction of the EventSourceHttpClient reconnect crash.
 *
 *   LogicException: A chunk passthru cannot yield more than one "isFirst()" chunk.
 *
 * Introduced by symfony/symfony#63692, present in symfony/http-client >= 7.4.8 (and 8.0.x).
 * Requires only symfony/http-client. No network or Mercure hub needed.
 *
 * Usage:
 *   php reproduce.php
 *
 * Affected version (>= 7.4.8):  prints "event #1" then dies with the LogicException.
 * Fixed version   (<= 7.4.7):   prints "event #1" and "event #2", then "OK".
 */

$autoloads = [
    // Throwaway project: `composer require symfony/http-client` next to this file.
    __DIR__.'/vendor/autoload.php',
    // This repository's Symfony app (run inside the api container or with its vendor/).
    __DIR__.'/../../api/vendor/autoload.php',
    // Fallback: current working directory.
    getcwd().'/vendor/autoload.php',
];

$loaded = false;
foreach ($autoloads as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        $loaded = true;
        break;
    }
}

if (!$loaded) {
    fwrite(STDERR, "Could not find a Composer autoloader. Run `composer require symfony/http-client` next to this file.\n");
    exit(1);
}

use Symfony\Component\HttpClient\Chunk\ServerSentEvent;
use Symfony\Component\HttpClient\EventSourceHttpClient;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

$sseHeaders = ['response_headers' => ['content-type' => 'text/event-stream']];

// Request #1: deliver one SSE event, then drop the connection with a (non-timeout) transport error.
// That error makes EventSourceHttpClient reconnect via AsyncContext::replaceRequest().
// Request #2: the reconnected stream. Its FIRST chunk is where the crash happens, because the closure
// now yields a second isFirst() chunk and AsyncResponse::openBuffer() refuses it.
$requestCount = 0;
$httpClient = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requestCount, $sseHeaders): MockResponse {
    ++$requestCount;

    if (1 === $requestCount) {
        return new MockResponse((static function (): Generator {
            yield "id: 1\nevent: msg\ndata: {\"n\":1}\n\n";

            throw new TransportException('connection dropped');
        })(), $sseHeaders);
    }

    return new MockResponse((static function (): Generator {
        yield "id: 2\nevent: msg\ndata: {\"n\":2}\n\n";
    })(), $sseHeaders);
});

// reconnectionTime = 10s, same as the documentation examples.
$client = new EventSourceHttpClient($httpClient, 10);
$source = $client->connect('http://hub/.well-known/mercure');

$seen = 0;
while ($source) {
    foreach ($client->stream($source, 2) as $chunk) {
        if ($chunk->isTimeout()) {
            continue;
        }

        if ($chunk->isLast()) {
            break 2;
        }

        if ($chunk instanceof ServerSentEvent) {
            printf("event #%d: id=%s data=%s\n", ++$seen, $chunk->getId(), trim($chunk->getData()));

            if ($seen >= 2) {
                break 2;
            }
        }
    }
}

echo "OK: both events received across a reconnect, no crash\n";
