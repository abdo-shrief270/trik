<?php

declare(strict_types=1);

namespace App\Support\Webhooks;

use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\ResponseLimit;
use App\Support\Http\ResponseTooLarge;
use App\Support\Http\SafeUrl;
use App\Support\Http\UnsafeUrl;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * One signed webhook POST to an address a seller gave Trik (#285; the store webhooks' rules, #121): the address is
 * SSRF-checked again on every call and the connection pinned to the checked address (SafeUrl), redirects are never
 * followed, the answer is read up to a cap and asked for uncompressed (ResponseLimit: only the status and 290
 * characters are kept), and the call times out. Returns what happened as a stable code; never throws for the
 * receiver's faults. The secret is read through a closure, so an unreadable one (#362) is a result, not a crash.
 */
final class WebhookSender
{
    public function __construct(private readonly SafeUrl $safe) {}

    /** @param Closure(): string $secret */
    public function send(string $url, Closure $secret, string $eventId, string $body, int $timeout = 10, int $maxResponseBytes = 1048576): WebhookAttempt
    {
        $timestamp = now()->getTimestamp();
        $started = hrtime(true);
        $status = null;
        $excerpt = null;
        $error = null;
        try {
            $http = Http::withHeaders([
                'Trik-Webhook-Id' => $eventId,
                'Trik-Webhook-Timestamp' => (string) $timestamp,
                'Trik-Signature' => WebhookSignature::sign($secret(), $timestamp, $body),
                'User-Agent' => 'Trik-Webhooks/1.0 (+https://trik.chat)',
            ])->withBody($body, 'application/json')->timeout($timeout)->connectTimeout(min(5, $timeout));
            $limit = new ResponseLimit($maxResponseBytes);
            $response = $limit->send($http, fn (PendingRequest $h): Response => $this->safe->send($h, 'POST', $url));
            $status = $response->status();
            $excerpt = self::excerpt($response->body());
            if ($response->redirect()) {
                $error = 'redirect-not-followed';
            } elseif (! $response->successful()) {
                $error = 'http-'.$status;
            }
        } catch (ResponseTooLarge $e) {
            // the status line was read before the transfer stopped: a 2xx is a delivery, whatever the body
            $status = $e->status;
            $excerpt = '('.$e->getMessage().')';
            $error = match (true) {
                $status === null => 'response-too-large',
                $status >= 200 && $status < 300 => null,
                $status >= 300 && $status < 400 => 'redirect-not-followed',
                default => 'http-'.$status,
            };
        } catch (UnsafeUrl) {
            $error = 'unsafe-url';
        } catch (UnreadableSecret $e) {
            report($e);
            $error = 'secret-unreadable';
        } catch (ConnectionException $e) {
            $error = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'connection-failed';
        } catch (Throwable $e) {
            report($e);
            $error = 'connection-failed';
        }

        return new WebhookAttempt($status, $excerpt === '' ? null : $excerpt, $error, (int) ((hrtime(true) - $started) / 1_000_000));
    }

    private static function excerpt(string $body): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', strip_tags($body))), 290);
    }
}
