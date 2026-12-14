<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use App\Support\Http\Problem;
use Modules\Campaigns\Infrastructure\Models\Campaign;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\WhatsApp\Application\NumberTemplates;
use Modules\WhatsApp\Domain\Messages\TemplateMessage;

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
        return strtolower($this->templates->approvedTemplate($numberId, $message, self::CATEGORIES)->category);
    }

    public static function message(Campaign $campaign): TemplateMessage
    {
        return new TemplateMessage($campaign->template_name, $campaign->template_language, array_values($campaign->template_components));
    }

    public static function purpose(string $category): ConsentPurpose
    {
        return $category === 'marketing' ? ConsentPurpose::Marketing : ConsentPurpose::Utility;
    }
}
