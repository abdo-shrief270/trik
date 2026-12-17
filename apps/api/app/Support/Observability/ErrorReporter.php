<?php

declare(strict_types=1);

namespace App\Support\Observability;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends reported exceptions to a Sentry-compatible service (#31) when observability.errors.dsn is set (Sentry,
 * GlitchTip, Bugsink: the envelope endpoint). Only what Laravel reports gets here (4xx problems are not reported).
 *
 * Scrubbed on purpose, the repository's privacy rules apply: no request body, headers, cookies, query string or IP;
 * the user is an id only; exception messages go through Redactor; stack frames carry file, line and function, never
 * arguments or variables. Tagged with the request id, workspace id and trace id, so an event leads to its log lines.
 * Rate limited per error and in all (a flood of one failing job must not become a flood of requests), and it never
 * throws: a reporter that fails only loses its own event.
 */
final class ErrorReporter
{
    public static function enabled(): bool
    {
        return self::dsn() !== null;
    }

    public function report(Throwable $e): void
    {
        $dsn = self::dsn();
        if ($dsn === null || ! $this->allowed($e)) {
            return;
        }

        try {
            $event = $this->event($e);
            $send = fn () => $this->send($dsn, $event);
            // after the response in a request; right away in a job or a command (a worker has no "after")
            app()->runningInConsole() ? $send() : \Illuminate\Support\defer($send, always: true);
        } catch (Throwable) {
            // never let reporting an error cause another one
        }
    }

    /** @return array<string, mixed> */
    public function event(Throwable $e): array
    {
        $exceptions = [];
        for ($x = $e, $n = 0; $x !== null && $n < 5; $x = $x->getPrevious(), $n++) {
            array_unshift($exceptions, [
                'type' => $x::class,
                'value' => mb_substr(Redactor::text($x->getMessage()), 0, 1000),
                'stacktrace' => ['frames' => $this->frames($x)],
            ]);
        }

        $trace = app()->bound(TraceContext::class) ? app(TraceContext::class) : null;
        $workspace = app()->resolved(TenantContext::class) ? app(TenantContext::class)->id() : null;
        $user = app()->bound('auth') && app('auth')->hasResolvedGuards() ? app('auth')->guard()->id() : null;
        $request = app()->runningInConsole() || ! app()->bound('request') ? null : app('request');

        return array_filter([
            'event_id' => bin2hex(random_bytes(16)),
            'timestamp' => microtime(true),
            'platform' => 'php',
            'level' => 'error',
            'logger' => 'trik',
            'environment' => (string) config('observability.errors.environment', config('app.env')),
            'release' => config('observability.errors.release') ?: null,
            'exception' => ['values' => $exceptions],
            'tags' => array_filter([
                'request_id' => is_string($id = Context::get('request_id')) ? $id : null,
                'workspace_id' => $workspace,
                'trace_id' => $trace?->traceId,
                'runtime' => app()->runningInConsole() ? 'console' : 'http',
            ], fn (mixed $v): bool => $v !== null),
            'contexts' => $trace?->active() ? ['trace' => ['trace_id' => $trace->traceId, 'span_id' => $trace->spanId]] : null,
            'user' => is_scalar($user) ? ['id' => (string) $user] : null,
            // the method and path only: never the query string (tokens), headers, cookies, body or address
            'request' => $request instanceof Request ? ['method' => $request->getMethod(), 'url' => $request->getSchemeAndHttpHost().'/'.Redactor::text(ltrim($request->path(), '/'))] : null,
        ], fn (mixed $v): bool => $v !== null && $v !== []);
    }

    /** @return list<array{filename: string, lineno: int, function: string, in_app: bool}> oldest call first (Sentry's order) */
    private function frames(Throwable $e): array
    {
        $base = base_path().'/';
        $frames = [['filename' => str_replace($base, '', $e->getFile()), 'lineno' => $e->getLine(), 'function' => '', 'in_app' => ! str_contains($e->getFile(), '/vendor/')]];
        foreach (array_slice($e->getTrace(), 0, 50) as $f) {
            $file = (string) ($f['file'] ?? '[internal]');
            $frames[] = [
                'filename' => str_replace($base, '', $file),
                'lineno' => (int) ($f['line'] ?? 0),
                'function' => (isset($f['class']) ? $f['class'].($f['type'] ?? '::') : '').$f['function'],
                'in_app' => $file !== '[internal]' && ! str_contains($file, '/vendor/'),
            ];
        }

        return array_reverse($frames);
    }

    private function allowed(Throwable $e): bool
    {
        $minute = (int) floor(time() / 60);
        $fingerprint = substr(sha1($e::class.'|'.$e->getFile().'|'.$e->getLine()), 0, 16);

        try {
            $store = Cache::store();
            foreach (["errors:all:{$minute}" => (int) config('observability.errors.per_minute', 60), "errors:{$fingerprint}:{$minute}" => (int) config('observability.errors.per_error_per_minute', 5)] as $key => $limit) {
                $store->add($key, 0, 120);
                if ((int) $store->increment($key) > $limit) {
                    return false;
                }
            }
        } catch (Throwable) {
            // no cache (Redis down): still report, but this process at most once per error and minute
            static $seen = [];
            if (($seen['minute'] ?? null) !== $minute) {
                $seen = ['minute' => $minute]; // only this minute's: a long-lived worker doesn't grow it forever
            }
            $key = $fingerprint.$minute;
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
        }

        return true;
    }

    /**
     * @param  array{key: string, endpoint: string}  $dsn
     * @param  array<string, mixed>  $event
     */
    private function send(array $dsn, array $event): void
    {
        try {
            $envelope = json_encode(['event_id' => $event['event_id'], 'sent_at' => gmdate('Y-m-d\TH:i:s\Z')], JSON_THROW_ON_ERROR)."\n"
                .json_encode(['type' => 'event'], JSON_THROW_ON_ERROR)."\n"
                .json_encode($event, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";

            Http::timeout(max(0.5, (float) config('observability.errors.timeout', 2.0)))
                ->withHeaders(['X-Sentry-Auth' => "Sentry sentry_version=7, sentry_client=trik-api/1.0, sentry_key={$dsn['key']}"])
                ->withBody($envelope, 'application/x-sentry-envelope')
                ->post($dsn['endpoint']);
        } catch (Throwable) {
            // best effort
        }
    }

    /** @return array{key: string, endpoint: string}|null from `https://<key>@<host>[:port]/<path/><project>` */
    public static function dsn(): ?array
    {
        $dsn = trim((string) config('observability.errors.dsn'));
        if ($dsn === '') {
            return null;
        }
        $parts = parse_url($dsn);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'], $parts['user'], $parts['path']) || ! in_array($parts['scheme'], ['http', 'https'], true)) {
            return null;
        }
        $path = trim($parts['path'], '/');
        $slash = strrpos($path, '/');
        $project = $slash === false ? $path : substr($path, $slash + 1);
        $prefix = $slash === false ? '' : '/'.substr($path, 0, $slash);
        if ($project === '' || preg_match('/^\w+$/', $project) !== 1) {
            return null;
        }
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        return ['key' => $parts['user'], 'endpoint' => "{$parts['scheme']}://{$host}{$prefix}/api/{$project}/envelope/"];
    }
}
