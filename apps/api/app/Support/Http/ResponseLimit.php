<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * A size cap for answers Trik reads from servers it doesn't control (#564 review): webhook receivers, WooCommerce sites,
 * Google. Without it a slow, endless or huge answer is read whole into memory, limited only by the timeout.
 *
 *  - the answer is asked for uncompressed (`Accept-Encoding: identity`, no decoding), so the bytes counted are the bytes
 *    kept: a small compressed answer can't unpack into gigabytes;
 *  - the transfer stops as soon as the declared length (Content-Length) or the bytes received pass the cap (Guzzle's
 *    progress callback aborts it), so at most the cap plus one network buffer is ever held;
 *  - exceeded() tells the caller afterwards (the client then sees a ConnectionException, or, with a handler that doesn't
 *    stream such as the tests' fakes, a body over the cap), and status() is the status line seen before the stop.
 *
 * One instance per call: it records what happened to that call.
 */
final class ResponseLimit
{
    private bool $exceeded = false;

    private ?int $status = null;

    public function __construct(public readonly int $maxBytes) {}

    public function on(PendingRequest $http): PendingRequest
    {
        return $http->withHeaders(['Accept-Encoding' => 'identity'])->withOptions([
            'decode_content' => false,
            'on_headers' => function (ResponseInterface $response): void {
                $this->status = $response->getStatusCode();
            },
            'progress' => function (int $downloadTotal, int $downloaded): bool {
                if ($downloadTotal > $this->maxBytes || $downloaded > $this->maxBytes) {
                    $this->exceeded = true;

                    return true; // aborts the transfer
                }

                return false;
            },
        ]);
    }

    /**
     * Runs $call with the cap and returns its response; throws ResponseTooLarge when the answer passed the cap (whether
     * the transfer was cut, which surfaces as a client exception, or the full body came back over it). Anything else
     * $call throws (a client failure, UnsafeUrl…) passes through as it was.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    public function send(PendingRequest $http, callable $call): Response
    {
        try {
            $response = $call($this->on($http));
        } catch (HttpClientException $e) {
            if ($this->exceeded) {
                throw new ResponseTooLarge($this->maxBytes, $this->status, $e);
            }

            throw $e;
        }
        if ($this->exceeded($response)) {
            throw new ResponseTooLarge($this->maxBytes, $response->status());
        }

        return $response;
    }

    /** True when the answer was longer than the cap (the transfer was cut, or the whole body came back over it). */
    public function exceeded(?Response $response = null): bool
    {
        if ($response !== null && strlen($response->body()) > $this->maxBytes) {
            $this->exceeded = true;
        }

        return $this->exceeded;
    }

    /** The status the server answered before the transfer was cut, if it got that far. */
    public function status(): ?int
    {
        return $this->status;
    }

    public static function megabytes(int|float $mb): self
    {
        return new self((int) ($mb * 1024 * 1024));
    }
}
