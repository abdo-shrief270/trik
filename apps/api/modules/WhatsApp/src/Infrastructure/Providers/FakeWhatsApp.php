<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Providers;

use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\MediaFile;
use Modules\WhatsApp\Domain\Messages\OutgoingMessage;
use Modules\WhatsApp\Domain\NumberInfo;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\WhatsApp\Domain\Template;

/** State behind FakeProvider: what was sent, which templates exist, queued failures. */
final class FakeWhatsApp
{
    /** @var list<array{number: string, to: PhoneNumber, message: OutgoingMessage, id: string, reply_to?: string|null}> */
    public array $sent = [];

    /** Runs while a message is at the provider (tests: a slow answer, what is in the database if the worker dies now). */
    public ?\Closure $whileSending = null;

    /** @var list<string> */
    public array $read = [];

    /** @var array<string, Template> */
    public array $templates = [];

    /** When set, listing templates fails with it (the provider is down). */
    public ?ProviderRequestFailed $templatesFailure = null;

    /** How many times the templates were listed (asked of the provider). */
    public int $templateListings = 0;

    /** @var list<int|null> the seconds each listing was given (null: no deadline) */
    public array $templateDeadlines = [];

    /** How long listing takes: a caller whose deadline comes sooner gets a retryable failure. */
    public int $templatesTakeSeconds = 0;

    /** What numberInfo() answers (null: a healthy number with no messaging limit, so Fake and dev campaigns aren't capped), or how it fails. */
    public ?NumberInfo $numberInfo = null;

    public ?ProviderRequestFailed $numberInfoFailure = null;

    /** Runs while numberInfo() is asked (tests: check no database transaction is open around a provider call). */
    public ?\Closure $whileAskingNumberInfo = null;

    /** @var array<string, array{url: string, secret: string}> */
    public array $webhooks = [];

    /** @var array<string, MediaFile> inbound files by media id (a missing id gets fake bytes) */
    public array $media = [];

    /** Every download fails with this (an expired media id, a provider outage) while set. */
    public ?ProviderRequestFailed $mediaFailure = null;

    /** @var list<string> media ids downloaded */
    public array $downloads = [];

    /** Runs during a download (tests: something else happening meanwhile, e.g. a second worker on the same file). */
    public ?\Closure $whileDownloading = null;

    /** @var list<array{number: string, id: string, mime: string, filename: string, bytes: string}> */
    public array $uploads = [];

    /** @var list<ProviderRequestFailed> */
    private array $failures = [];

    public function failNext(ProviderRequestFailed $failure): void
    {
        $this->failures[] = $failure;
    }

    public function takeFailure(): ?ProviderRequestFailed
    {
        return array_shift($this->failures);
    }
}
