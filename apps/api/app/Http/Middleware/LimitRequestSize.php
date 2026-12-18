<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses oversized bodies before any work (also set at the edge: Caddy `request_body max_size`).
 * Webhooks get a tighter limit than the app API (1 MiB), except WhatsApp's (5 MiB: Meta batches changes in one delivery).
 * Media uploads (POST /v1/media) get WhatsApp's largest file (101 MiB).
 */
final class LimitRequestSize
{
    public function handle(Request $request, Closure $next): Response
    {
        $limit = (int) match (true) {
            $request->is('webhooks/whatsapp', 'webhooks/whatsapp/*') => config('trik.max_body_bytes.whatsapp_webhooks', 5_242_880),
            $request->is('webhooks/*') => config('trik.max_body_bytes.webhooks', 1_048_576),
            // media uploads (#94): up to WhatsApp's 100 MB document
            $request->isMethod('POST') && $request->is('v1/media') => config('trik.max_body_bytes.media_uploads', 105_906_176),
            default => config('trik.max_body_bytes.api', 2_097_152),
        };

        $declared = (int) $request->headers->get('Content-Length', '0');

        if ($declared > $limit || strlen($request->getContent()) > $limit) {
            throw Problem::make(413, 'payload-too-large', "The request body is larger than {$limit} bytes.");
        }

        return $next($request);
    }
}
