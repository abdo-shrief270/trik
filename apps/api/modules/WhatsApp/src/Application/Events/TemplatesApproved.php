<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Events;

/** Meta approved a template (its status webhook, #52): one entry per number of the WABA that has it. After commit. */
final readonly class TemplatesApproved
{
    /** @param list<array{id: string, name: string, language: string, created_by: string|null}> $templates */
    public function __construct(public string $workspaceId, public array $templates) {}
}
