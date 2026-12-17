<?php

declare(strict_types=1);

namespace App\Support\Observability;

/**
 * The current trace (W3C Trace Context, #31): one per request or job (a scoped binding, so Octane and queue workers
 * start each one empty). Started by TraceRequests (HTTP) and Tracing's job listeners; read by the log processor, the
 * error reporter and the span export. Ids are lowercase hex: 32 characters for the trace, 16 for a span.
 */
final class TraceContext
{
    public ?string $traceId = null;

    public ?string $spanId = null;

    public ?string $parentSpanId = null;

    public bool $sampled = false;

    /** Start time, nanoseconds since the epoch. */
    public int $startNs = 0;

    /** @var list<array{0: ?string, 1: ?string, 2: ?string, 3: bool, 4: int}> spans this one interrupted (a job run in a request: the sync queue) */
    private array $stack = [];

    public function active(): bool
    {
        return $this->traceId !== null && $this->spanId !== null;
    }

    /**
     * Starts a span: a child of $parent (a `traceparent` header value) when it is valid, else a new trace. With
     * $followSampled false (a header from the internet) the parent's sampled flag is ignored and the ratio decides: a
     * client can't make every request export a span.
     */
    public function start(?string $parent, float $sampleRatio, bool $followSampled = true): void
    {
        $parsed = $parent !== null ? self::parse($parent) : null;
        $this->traceId = $parsed['trace_id'] ?? bin2hex(random_bytes(16));
        $this->parentSpanId = $parsed['span_id'] ?? null;
        $this->spanId = bin2hex(random_bytes(8));
        $this->sampled = $parsed !== null && $followSampled ? $parsed['sampled'] : ($sampleRatio >= 1.0 || ($sampleRatio > 0.0 && mt_rand() / mt_getrandmax() < $sampleRatio));
        $this->startNs = (int) round(microtime(true) * 1_000_000) * 1000;
    }

    /** Starts a child span (a job), keeping the current one to come back to with end(). */
    public function begin(?string $parent, float $sampleRatio): void
    {
        $this->stack[] = [$this->traceId, $this->spanId, $this->parentSpanId, $this->sampled, $this->startNs];
        $this->start($parent, $sampleRatio);
    }

    /** Back to the span begin() interrupted (none: stays as it is). */
    public function end(): void
    {
        $previous = array_pop($this->stack);
        if ($previous !== null) {
            [$this->traceId, $this->spanId, $this->parentSpanId, $this->sampled, $this->startNs] = $previous;
        }
    }

    /** This span as a `traceparent` header value (what a child continues from). */
    public function traceparent(): ?string
    {
        return $this->active() ? sprintf('00-%s-%s-%s', $this->traceId, $this->spanId, $this->sampled ? '01' : '00') : null;
    }

    /** @return array{trace_id: string, span_id: string, sampled: bool}|null */
    public static function parse(string $header): ?array
    {
        if (preg_match('/^00-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/', strtolower(trim($header)), $m) !== 1
            || $m[1] === str_repeat('0', 32) || $m[2] === str_repeat('0', 16)) {
            return null;
        }

        return ['trace_id' => $m[1], 'span_id' => $m[2], 'sampled' => (hexdec($m[3]) & 1) === 1];
    }
}
