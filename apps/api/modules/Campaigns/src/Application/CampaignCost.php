<?php

declare(strict_types=1);

namespace Modules\Campaigns\Application;

use Modules\Contacts\Application\ContactConsents;
use Modules\Contacts\Application\ContactDirectory;
use Modules\Contacts\Application\Segments;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Inbox\Application\ConversationReader;
use Modules\MessageCosts\Application\CostEstimate;

/**
 * What sending a campaign would cost (#125): the consent-allowed audience grouped by market (one query), the
 * recipients inside a free entry point now (Inbox's free windows, at most 5,000, re-checked for consent), priced by
 * MessageCosts at today's rate for the template's category, with the month's budget after it.
 */
final class CampaignCost
{
    public function __construct(
        private readonly ContactConsents $consents,
        private readonly ContactDirectory $contacts,
        private readonly ConversationReader $conversations,
        private readonly CostEstimate $estimates,
        private readonly Segments $segments,
    ) {}

    /** @return array<string, mixed> the `CampaignCostEstimate` shape */
    public function estimate(string $workspaceId, ConsentPurpose $purpose, ?string $segmentId = null): array
    {
        $codes = CostEstimate::countryCodes();
        $recipients = [];
        foreach ($this->consents->audienceByCountryCode($purpose, array_map('strval', array_keys($codes)), segmentId: $segmentId) as $code => $n) {
            $market = $codes[$code] ?? 'other';
            $recipients[$market] = ($recipients[$market] ?? 0) + $n;
        }

        $free = [];
        $inWindow = $this->conversations->freeEntryContacts();
        if ($inWindow !== []) {
            $allowed = array_map('strval', array_keys($this->consents->allowedAmong($inWindow, $purpose)));
            if ($segmentId !== null) {
                $allowed = $this->segments->among($segmentId, $allowed); // the campaign's segment (#124)
            }
            foreach ($this->contacts->find(array_map('strval', $allowed)) as $contact) {
                $market = CostEstimate::marketOf((string) $contact['phone']);
                $free[$market] = ($free[$market] ?? 0) + 1;
            }
        }

        return $this->estimates->estimate($workspaceId, $purpose->value, $recipients, $free);
    }
}
