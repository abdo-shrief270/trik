<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Sending;

use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\Utils;
use Modules\WhatsApp\Application\Contracts\SendsConcurrently;
use Modules\WhatsApp\Application\Contracts\WhatsAppProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\PhoneNumber;
use Throwable;

/**
 * The campaign messages this worker process has on their way to WhatsApp, all campaigns together, on connections that are kept
 * (curl_multi, HTTP/1.1: one that breaks takes one message with it). Nothing waits here for an answer: tick() lets curl work for a
 * few milliseconds.
 *
 * A singleton that outlives the job: a run that makes way for a customer's message leaves its calls open here, and SettleOpenCalls
 * or the next run writes their answers down. Each call knows its workspace and campaign (CampaignRef); nothing else of a workspace is kept.
 *
 * @phpstan-import-type Send from BroadcastSends
 */
final class OpenCalls
{
    /** Calls a worker has open at most: what a killed one leaves unknown, and what it needs in memory. */
    public const int MOST = 100;

    /** An answer that takes longer is none, as CloudApiProvider has it. */
    private const float TIMEOUT_SECONDS = 15.0;

    /** After longer without a tick() what came meanwhile is read first, before anything is given up. */
    private const float AWAY_SECONDS = 0.1;

    private const float STEP_SECONDS = 0.005;

    private ?CurlMultiHandler $curl = null;

    /** @var array<int, OpenCall> */
    private array $open = [];

    /** @var list<OpenCall> answered, and not written down yet */
    private array $answered = [];

    private float $ticked = 0.0;

    /** @var array<string, float> provider => seconds its answers take, the last ones count most */
    private array $answerSeconds = [];

    /**
     * What it throws was thrown before anything went out.
     *
     * @param  Send  $send
     */
    public function start(WhatsAppProvider $provider, CampaignRef $campaign, object $send, PhoneNumber $to, OutgoingMessage $message): void
    {
        $call = new OpenCall($campaign, $send);

        if ($provider instanceof SendsConcurrently) {
            $call->promise = $provider->sendLater($to, $message, $send->id, $this->curl(), $call->leaves(...));
            $call->promise->then($call->ends(...), $call->ends(...));
        } else {
            $call->leaves();
            try {
                $call->ends($provider->send($to, $message, rowId: $send->id));
            } catch (Throwable $e) {
                $call->ends($e);
            }
        }
        if ($call->answer === null) {
            $this->open[spl_object_id($call)] = $call;
        } else {
            $this->answered[] = $call;
        }
    }

    /** Lets the calls go on, for $seconds at most and a few milliseconds as a rule. */
    public function tick(float $seconds = 0.0): void
    {
        if (($wait = min($seconds, self::STEP_SECONDS)) > 0) {
            usleep((int) ($wait * 1e6));
        }
        for ($times = hrtime(true) / 1e9 - $this->ticked > self::AWAY_SECONDS ? 3 : 1; $times > 0; $times--) {
            $this->curl?->tick();
        }
        Utils::queue()->run(); // answers that needed no connection (Http::fake)

        $now = $this->ticked = hrtime(true) / 1e9;
        foreach ($this->open as $id => $call) {
            if ($call->answer === null && $now - $call->started > self::TIMEOUT_SECONDS) {
                $call->giveUp();
            }
            if ($call->answer !== null) {
                unset($this->open[$id]);
                $this->answered[] = $call;
                $this->learn($call);
            }
        }
    }

    /**
     * The answers that came, once: of every campaign, of one, or of all but one.
     *
     * @return list<OpenCall>
     */
    public function take(?string $only = null, ?string $except = null): array
    {
        $mine = fn (OpenCall $c): bool => ($only === null || $c->campaign->broadcastId === $only) && $c->campaign->broadcastId !== $except;
        $taken = array_values(array_filter($this->answered, $mine));
        $this->answered = array_values(array_filter($this->answered, fn (OpenCall $c): bool => ! $mine($c)));

        return $taken;
    }

    /** Calls without an answer; $broadcastId null: of every campaign. */
    public function open(?string $broadcastId = null): int
    {
        return $broadcastId === null ? count($this->open) : count(array_filter($this->open, fn (OpenCall $c): bool => $c->campaign->broadcastId === $broadcastId));
    }

    /** Is there anything of another campaign than this one? */
    public function others(string $broadcastId): bool
    {
        return array_any([...$this->open, ...$this->answered], fn (OpenCall $c): bool => $c->campaign->broadcastId !== $broadcastId);
    }

    public function none(): bool
    {
        return $this->open === [] && $this->answered === [];
    }

    /** Has every request of this campaign's calls gone out? One that hasn't goes nowhere while the worker does something else. */
    public function allLeft(string $broadcastId): bool
    {
        return array_all($this->open, fn (OpenCall $c): bool => $c->left || $c->campaign->broadcastId !== $broadcastId);
    }

    /**
     * Drops those that haven't gone out: WhatsApp never saw them.
     *
     * @return list<Send>
     */
    public function dropUnsent(string $broadcastId): array
    {
        $dropped = [];
        foreach ($this->open as $id => $call) {
            if (! $call->left && $call->answer === null && $call->campaign->broadcastId === $broadcastId) {
                unset($this->open[$id]);
                $call->giveUp();
                $dropped[] = $call->send;
            }
        }

        return $dropped;
    }

    /** Seconds WhatsApp takes to answer, or null before the first answer in this process. */
    public function answerSeconds(string $provider): ?float
    {
        return $this->answerSeconds[$provider] ?? null;
    }

    /** Only from answers: how long nobody answered says nothing about how many calls keep the number's rate. */
    private function learn(OpenCall $call): void
    {
        if ($call->answer instanceof ProviderRequestFailed && $call->answer->httpStatus === null) {
            return;
        }
        $provider = $call->campaign->provider;
        $before = $this->answerSeconds[$provider] ?? $call->took;
        $this->answerSeconds[$provider] = $before + ($call->took - $before) / 10;
    }

    private function curl(): CurlMultiHandler
    {
        return $this->curl ??= new CurlMultiHandler(['select_timeout' => 0.001, 'max_idle_handles' => self::MOST, 'options' => [CURLMOPT_MAXCONNECTS => self::MOST]]);
    }
}
