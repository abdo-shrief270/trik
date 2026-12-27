<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application\Sending;

use Modules\WhatsApp\Domain\Messages\TemplateMessage;

/** Whose a call is: enough to write its answer down when the job that made it is over. */
final readonly class CampaignRef
{
    public function __construct(
        public string $workspaceId,
        public string $numberId,
        public string $broadcastId,
        public TemplateMessage $template,
        /** Provider's value: how fast it answers is learnt for each. */
        public string $provider,
    ) {}
}
