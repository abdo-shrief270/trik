<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Http\Problem;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Channels\Application\TrackedLinks;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;
use Modules\WhatsApp\Domain\Template;

/**
 * Campaign templates: approved on the campaign's number, MARKETING or UTILITY only (never AUTHENTICATION). The
 * category decides who may receive it (ConsentRules): marketing needs an opt-in, utility goes to existing customers
 * except those who opted out.
 */
final class CampaignTemplates
{
    public const array CATEGORIES = ['marketing', 'utility'];

    public function __construct(private readonly NumberTemplates $templates) {}

    /**
     * The template's category as the number has it now.
     *
     * @throws Problem 422 template-not-approved / template-category-not-allowed, 409 number-disconnected,
     *                 503 templates-unavailable
     */
    public function check(string $numberId, TemplateMessage $message): string
    {
        return strtolower($this->approved($numberId, $message)->category);
    }

    /**
     * The approved template as the number has it (its components: the tracked links are checked against them).
     *
     * @throws Problem see check()
     */
    public function approved(string $numberId, TemplateMessage $message): Template
    {
        return $this->templates->approvedTemplate($numberId, $message, self::CATEGORIES);
    }

    /** The approved template with its components (the check's cache keeps none): to check tracked links against. */
    public function withComponents(string $numberId, TemplateMessage $message, Template $approved): Template
    {
        return $approved->components !== [] ? $approved : ($this->templates->withComponents($numberId, $message) ?? $approved);
    }

    /** The message as sent: the campaign's components, with a marker where each tracked link goes (#128). */
    public static function message(Campaign $campaign): TemplateMessage
    {
        return new TemplateMessage($campaign->template_name, $campaign->template_language, app(TrackedLinks::class)->apply($campaign->id, array_values($campaign->template_components)));
    }

    public static function purpose(string $category): ConsentPurpose
    {
        return $category === 'marketing' ? ConsentPurpose::Marketing : ConsentPurpose::Utility;
    }
}
