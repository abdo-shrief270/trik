<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use Closure;
use DateTimeInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Promises\LazyPromise;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Modules\WhatsApp\Application\ConnectedNumber;
use Modules\WhatsApp\Application\Contracts\SendsConcurrently;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Exceptions\MediaTooLarge;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Application\Exceptions\UnsupportedCapability;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Domain\MediaFile;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\SendResult;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/** Shared behaviour for providers that speak the Cloud API wire format. */
abstract class CloudApiProvider implements SendsConcurrently, WhatsAppProvider
{
    /**
     * Meta error codes that are worth retrying: throttling, temporary errors, pair rate limits.
     * https://developers.facebook.com/docs/whatsapp/cloud-api/support/error-codes
     */
    private const RETRYABLE_CODES = ['1', '2', '4', '80007', '130429', '131000', '131016', '131048', '131056', '133004'];

    private const int TIMEOUT_SECONDS = 15;

    private const int CONNECT_TIMEOUT_SECONDS = 5;

    /** A connection that did nothing for longer isn't used again: the other side may be about to close it. */
    private const int KEEP_SECONDS = 30;

    public function __construct(
        protected readonly ConnectedNumber $number,
        protected readonly HttpFactory $http,
    ) {}

    abstract protected function client(): PendingRequest;

    abstract protected function messagesPath(): string;

    /** Where files are uploaded for sending (Meta: /{phone-number-id}/media, 360dialog: /media). */
    abstract protected function mediaPath(): string;

    /**
     * The download URL a media lookup returned, as this provider fetches it (360dialog proxies Meta's host).
     *
     * @param  array<string, mixed>  $options  Guzzle options (the sink, the size checks, redirects)
     */
    abstract protected function mediaDownload(string $url, array $options): Response;

    public function downloadMedia(string $mediaId, ?int $maxBytes = null): MediaFile
    {
        $this->guard(Capability::Media);
        if (preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $mediaId) !== 1) {
            throw new ProviderRequestFailed('Not a media id.', retryable: false);
        }
        // a fresh lookup every time: the URL it returns works for 5 minutes only
        $meta = $this->request('get', '/'.rawurlencode($mediaId));
        $url = $meta['url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new ProviderRequestFailed("No download URL for media {$mediaId}.", retryable: false);
        }
        $size = is_numeric($meta['file_size'] ?? null) ? (int) $meta['file_size'] : null;
        if ($maxBytes !== null && $size !== null && $size > $maxBytes) {
            throw new MediaTooLarge($size, $maxBytes);
        }

        // streamed to a temporary file, never held whole in memory (a document may be 100 MB), and cut off as soon as
        // the provider announces or sends more than the limit
        $local = (string) tempnam(sys_get_temp_dir(), 'trik-inbound-');
        $over = null;
        try {
            $response = $this->mediaDownload($url, [
                'sink' => $local,
                // https only, a few hops at most (Guzzle drops the credentials when a redirect changes host)
                'allow_redirects' => ['max' => 3, 'protocols' => ['https'], 'strict' => true, 'referer' => false],
                'on_headers' => function (ResponseInterface $r) use ($maxBytes, &$over): void {
                    $length = $r->getHeaderLine('Content-Length');
                    if ($maxBytes !== null && is_numeric($length) && (int) $length > $maxBytes) {
                        $over = (int) $length;
                        throw new MediaTooLarge($over, $maxBytes);
                    }
                },
                'progress' => function (mixed $total, mixed $downloaded) use ($maxBytes, &$over): void {
                    if ($maxBytes !== null && is_numeric($downloaded) && (int) $downloaded > $maxBytes) {
                        $over = (int) $downloaded;
                        throw new MediaTooLarge($over, $maxBytes);
                    }
                },
            ]);
            if ($response->failed()) {
                throw $this->failure($response);
            }
            clearstatcache(true, $local);
            $size = (int) filesize($local);
            if ($maxBytes !== null && $size > $maxBytes) {
                throw new MediaTooLarge($size, $maxBytes);
            }
        } catch (Throwable $e) {
            @unlink($local);
            if ($over !== null && $maxBytes !== null) {
                throw new MediaTooLarge($over, $maxBytes);
            }
            if ($e instanceof ConnectionException) {
                throw new ProviderRequestFailed('Could not download the media: '.self::withoutQuery($e->getMessage()), retryable: true, previous: $e);
            }
            throw $e;
        }
        $mime = $meta['mime_type'] ?? $response->header('Content-Type');

        return new MediaFile(is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream', path: $local);
    }

    public function uploadMedia(string $mimeType, string $filename, mixed $body): string
    {
        $this->guard(Capability::Media);
        try {
            $response = $this->client()->asMultipart()->timeout(120)
                ->attach('file', $body, $filename, ['Content-Type' => $mimeType])
                ->post($this->mediaPath(), ['messaging_product' => 'whatsapp', 'type' => $mimeType]);
        } catch (ConnectionException $e) {
            throw new ProviderRequestFailed('Could not reach '.$this->provider()->value.': '.self::withoutQuery($e->getMessage()), retryable: true, previous: $e);
        }
        if ($response->failed()) {
            throw $this->failure($response);
        }
        $id = $response->json('id');
        if (! is_string($id) || $id === '') {
            throw new ProviderRequestFailed('The provider took the file but returned no media id.', retryable: false);
        }

        return $id;
    }

    public function supports(Capability $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    public function send(PhoneNumber $to, OutgoingMessage $message, ?string $replyToMessageId = null, ?string $rowId = null): SendResult
    {
        if ($message->type() === 'interactive') {
            $this->guard(Capability::InteractiveMessages);
        }

        return $this->accepted($this->request('post', $this->messagesPath(), $this->body($to, $message, $replyToMessageId, $rowId)));
    }

    public function sendLater(PhoneNumber $to, OutgoingMessage $message, string $rowId, callable $handler, Closure $leaves): PromiseInterface
    {
        if ($message->type() === 'interactive') {
            $this->guard(Capability::InteractiveMessages);
        }
        $left = false;
        // no time limit of curl's: it would count what the worker does in between, with the answer already there (OpenCalls has its own)
        $request = $this->client()->async()->setHandler($handler)->timeout(0)->withOptions(['curl' => [
            CURLOPT_MAXAGE_CONN => self::KEEP_SECONDS,
            // curl sends a request again by itself when a kept connection closes without an answer. This is asked before each time
            CURLOPT_PREREQFUNCTION => static function () use ($leaves, &$left): int {
                $go = $leaves();
                $left = true;

                return $go ? CURL_PREREQFUNC_OK : CURL_PREREQFUNC_ABORT;
            },
        ]])->post($this->messagesPath(), $this->body($to, $message, null, $rowId));

        return ($request instanceof LazyPromise ? $request->buildPromise() : $request)->then(function (Response|Throwable $answer) use (&$left): SendResult {
            return $this->accepted($this->read($answer, $left));
        });
    }

    /** @return array<string, mixed> */
    private function body(PhoneNumber $to, OutgoingMessage $message, ?string $replyToMessageId, ?string $rowId): array
    {
        return [...CloudApiPayload::message($to, $message, $replyToMessageId), ...($rowId === null ? [] : $this->tag($rowId))];
    }

    /** @param array<string, mixed> $response */
    private function accepted(array $response): SendResult
    {
        $id = data_get($response, 'messages.0.id');

        if (! is_string($id) || $id === '') {
            throw new ProviderRequestFailed('Provider accepted the message but returned no id.', retryable: false);
        }

        return new SendResult($id);
    }

    /**
     * What goes along with a message and comes back with its statuses: documented by Meta alone.
     *
     * @return array<string, string>
     */
    protected function tag(string $rowId): array
    {
        return [];
    }

    public function markRead(string $messageId): void
    {
        $this->guard(Capability::MarkRead);

        $this->request('post', $this->messagesPath(), [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $messageId,
        ]);
    }

    protected function guard(Capability $capability): void
    {
        if (! $this->supports($capability)) {
            throw UnsupportedCapability::for($this->provider(), $capability);
        }
    }

    /**
     * @param  'get'|'post'|'delete'  $method
     * @param  array<string, mixed>  $data  JSON body (post) or query (get/delete)
     * @param  DateTimeInterface|null  $deadline  not sent once it has passed, and never waits past it (the timeouts
     *                                            shrink to the time left)
     * @return array<string, mixed>
     *
     * @throws ProviderRequestFailed
     */
    protected function request(string $method, string $path, array $data = [], ?DateTimeInterface $deadline = null): array
    {
        $client = $this->client();

        if ($deadline !== null) {
            $left = now()->diffInMilliseconds($deadline, false) / 1000;
            // under 100 ms isn't worth a request (and curl reads a timeout under 1 ms as none)
            if ($left < 0.1) {
                throw new ProviderRequestFailed('Ran out of time asking '.$this->provider()->value.'.', retryable: true);
            }
            $client = $client->timeout(min(self::TIMEOUT_SECONDS, $left))->connectTimeout(min(self::CONNECT_TIMEOUT_SECONDS, $left));
        }

        try {
            $answer = match ($method) {
                'get' => $client->get($path, $data),
                'post' => $client->post($path, $data),
                'delete' => ($data === [] ? $client : $client->withQueryParameters($data))->delete($path),
            };
        } catch (ConnectionException|RequestException $e) {
            $answer = $e;
        }

        return $this->read($answer);
    }

    /**
     * What came back for a request, or what came instead.
     *
     * @param  bool  $left  it is known that the request went out
     * @return array<string, mixed>
     *
     * @throws ProviderRequestFailed
     */
    private function read(Response|Throwable $answer, bool $left = false): array
    {
        if ($answer instanceof ConnectionException) {
            // only a connection that was never made leaves no doubt: name lookup, connect, TLS (Guzzle's ConnectException)
            throw new ProviderRequestFailed('Could not reach '.$this->provider()->value.': '.self::withoutQuery($answer->getMessage()), retryable: true, previous: $answer,
                mayHaveArrived: $left || ! $answer->getPrevious() instanceof ConnectException);
        }
        // the answer broke off after its first lines: an exception, or (asked for later) an answer with curl's error beside it
        $cut = match (true) {
            $answer instanceof RequestException => $answer->response,
            $answer instanceof Response && ! in_array($answer->transferStats?->getHandlerErrorData(), [null, 0], true) => $answer,
            default => null,
        };
        if ($cut !== null) {
            // only a refusal is one without the rest
            throw new ProviderRequestFailed('The answer of '.$this->provider()->value.' broke off.', retryable: true, httpStatus: $cut->status(), previous: $answer instanceof Throwable ? $answer : null,
                mayHaveArrived: ! $cut->clientError() || $cut->status() === 429);
        }
        if ($answer instanceof Throwable) {
            throw $answer;
        }

        if ($answer->failed()) {
            throw $this->failure($answer);
        }

        $json = $answer->json();

        return is_array($json) ? $json : [];
    }

    /** The HTTP client's messages end with the whole address: its query can hold a proof or a signature. */
    private static function withoutQuery(string $message): string
    {
        return (string) preg_replace('/\?\S*/', '', $message);
    }

    protected function failure(Response $response): ProviderRequestFailed
    {
        $error = $response->json('error') ?? $response->json('meta') ?? [];
        $error = is_array($error) ? $error : [];
        $said = isset($error['code']) || isset($error['message']) || isset($error['developer_message']); // the API's own error, not a gateway's page
        $code = isset($error['code']) && is_scalar($error['code']) ? (string) $error['code'] : null;
        $message = $error['message'] ?? $error['developer_message'] ?? $response->body();

        $retryAfter = $response->header('Retry-After');

        return new ProviderRequestFailed(
            is_string($message) && $message !== '' ? $message : 'HTTP '.$response->status(),
            retryable: $response->status() === 429 || $response->serverError() || in_array($code, self::RETRYABLE_CODES, true),
            httpStatus: $response->status(),
            providerCode: $code,
            // seconds only (an HTTP date is rare from these APIs): capped at 10 minutes
            retryAfter: is_numeric($retryAfter) ? max(1, min(600, (int) $retryAfter)) : null,
            // packages/contracts/fixtures/whatsapp-send-answers.json, as services/internal/dispatch reads them: a gateway may have
            // passed the request on before it answered 5xx itself
            mayHaveArrived: $response->serverError() && ! $said,
        );
    }

    protected function base(PendingRequest $request): PendingRequest
    {
        return $request->acceptJson()->asJson()->timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::CONNECT_TIMEOUT_SECONDS);
    }
}
