<?php

declare(strict_types=1);

namespace Modules\Channels\Http\Controllers;

use App\Support\Http\Problem;
use App\Support\Http\ProblemRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Modules\Channels\Application\Webchat;
use Modules\Channels\Infrastructure\Models\Account;

/**
 * The website chat's public API (#275), outside /v1: no session, no cookies, CORS only for the widget's allowed
 * websites (no credentials). The visitor's token travels in `X-Visitor-Token`. Errors are problem+json, with the CORS
 * headers when the site is allowed (so the widget can read them).
 *
 *   OPTIONS /webchat/{key}/{path}       preflight
 *   POST    /webchat/{key}/session      open or resume: { visitor_token? }
 *   GET     /webchat/{key}/messages     the visitor's messages (?after={message id})
 *   POST    /webchat/{key}/messages     { text, name?, website (honeypot: leave empty) }
 *   POST    /webchat/{key}/handoff      "continue on WhatsApp": { language? } → { url }
 */
final class WebchatController
{
    public function preflight(Request $request, string $key, Webchat $webchat): Response
    {
        $origin = $request->headers->get('Origin');
        try {
            $webchat->inWidget($key, $origin, fn (Account $w): bool => true);
        } catch (Problem) {
            return response('', 403);
        }

        return self::cors(response('', 204), (string) $origin)->withHeaders([
            'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Accept, X-Visitor-Token',
            'Access-Control-Max-Age' => '600',
        ]);
    }

    public function session(Request $request, string $key, Webchat $webchat): JsonResponse
    {
        return $this->respond($request, $key, $webchat, function (Account $widget) use ($request, $webchat): JsonResponse {
            $data = $request->validate(['visitor_token' => ['sometimes', 'nullable', 'string', 'max:300']]);

            return response()->json(['data' => $webchat->session($widget, $data['visitor_token'] ?? null, (string) $request->ip())], 201);
        });
    }

    public function messages(Request $request, string $key, Webchat $webchat): JsonResponse
    {
        return $this->respond($request, $key, $webchat, function (Account $widget) use ($request, $webchat): JsonResponse {
            $data = $request->validate(['after' => ['sometimes', 'uuid']]);

            $page = $webchat->messages($widget, self::token($request), $data['after'] ?? null);

            return response()->json(['data' => $page['messages'], 'meta' => ['seen_up_to' => $page['seen_up_to']]]);
        });
    }

    public function send(Request $request, string $key, Webchat $webchat): JsonResponse
    {
        return $this->respond($request, $key, $webchat, function (Account $widget) use ($request, $webchat): JsonResponse {
            $data = $request->validate([
                'text' => ['required', 'string', 'max:2000'],
                'name' => ['sometimes', 'nullable', 'string', 'max:80'],
                'website' => ['sometimes', 'nullable', 'string', 'max:200'],
            ]);
            $honeypot = is_string($data['website'] ?? null) && $data['website'] !== '';

            return response()->json(['data' => $webchat->send($widget, self::token($request), $data['text'], $data['name'] ?? null, $honeypot, (string) $request->ip())], 201);
        });
    }

    public function handoff(Request $request, string $key, Webchat $webchat): JsonResponse
    {
        return $this->respond($request, $key, $webchat, function (Account $widget) use ($request, $webchat): JsonResponse {
            $data = $request->validate(['language' => ['sometimes', 'in:ar,en']]);

            return response()->json(['data' => $webchat->handoff($widget, self::token($request), $data['language'] ?? 'ar', (string) $request->ip())], 201);
        });
    }

    /** @param callable(Account): JsonResponse $fn */
    private function respond(Request $request, string $key, Webchat $webchat, callable $fn): JsonResponse
    {
        $origin = $request->headers->get('Origin');
        $allowed = false;
        try {
            $response = $webchat->inWidget($key, $origin, function (Account $widget) use (&$allowed, $fn): JsonResponse {
                $allowed = true;

                return $fn($widget);
            });
        } catch (Problem|ValidationException $e) {
            $response = ProblemRenderer::render($e, $request);
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $allowed ? self::cors($response, (string) $origin) : $response;
    }

    /**
     * @template R of \Symfony\Component\HttpFoundation\Response
     *
     * @param  R  $response
     * @return R
     */
    private static function cors(\Symfony\Component\HttpFoundation\Response $response, string $origin): \Symfony\Component\HttpFoundation\Response
    {
        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Vary', 'Origin');
        $response->headers->set('Access-Control-Expose-Headers', 'Retry-After');

        return $response;
    }

    private static function token(Request $request): string
    {
        $token = $request->headers->get('X-Visitor-Token');

        return is_string($token) && $token !== '' ? $token : throw Problem::make(401, 'visitor-token-invalid', 'Open the chat again.');
    }
}
