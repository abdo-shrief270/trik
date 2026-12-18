<?php

declare(strict_types=1);

namespace Modules\Ai\Application\Agent;

/** What a tool returned to the model, and what Trik keeps of it. */
final readonly class ToolOutcome
{
    /**
     * @param  'ok'|'refused'|'error'  $status
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        public string $status,
        public array $data,
        public ?string $code = null,
        /** the tool asked for a person: the reason, and the model's summary for the team */
        public ?string $handoffReason = null,
        public ?string $handoffSummary = null,
        public bool $orderCreated = false,
    ) {}

    /** @param array<string, mixed> $data */
    public static function ok(array $data, bool $orderCreated = false): self
    {
        return new self('ok', $data, orderCreated: $orderCreated);
    }

    public static function refused(string $code, string $why): self
    {
        return new self('refused', ['error' => $code, 'detail' => $why], $code);
    }

    public function content(): string
    {
        return (string) json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function isError(): bool
    {
        return $this->status !== 'ok';
    }
}
