<?php

declare(strict_types=1);

namespace Modules\Confirmation\Application;

use App\Support\Tenancy\TenantContext;
use Modules\Confirmation\Infrastructure\Models\ConfirmationSettings;

/**
 * System Lab (ADR 0014): a lab workspace starts like a pilot seller's, with confirmation on over its lab number and
 * the lab provider's approved Arabic template, so a lab store order runs the real confirmation engine.
 */
final class LabSetup
{
    public const string TEMPLATE = 'order_confirmation_ar';

    public function __construct(private readonly TenantContext $tenant) {}

    public function enable(string $numberId): void
    {
        $settings = ConfirmationSettings::current();
        $settings->fill(['enabled' => true, 'number_id' => $numberId, 'template_name' => self::TEMPLATE, 'template_language' => 'ar']);
        $settings->workspace_id = $this->tenant->require();
        $settings->save();
    }
}
