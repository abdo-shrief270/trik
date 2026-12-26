<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Capability;
use Modules\WhatsApp\Infrastructure\Models\ManagedTemplate;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Throwable;

/**
 * Where the active workspace's first confirmation template stands with WhatsApp: the setup checklist's third step (the seller's
 * home page and Trik HQ). A template counts when it can ask for a confirmation (NumberTemplates::asksToConfirm), or when it is
 * the one the confirmation settings send. What Trik tracks answers first, with its date; then the last list read from the
 * provider; the provider itself only when neither knows, within BUDGET_SECONDS for every number together. A template made in
 * Meta's own pages has no date here.
 */
final class ConfirmationTemplate
{
    public const int BUDGET_SECONDS = 5;

    private const int MOST_NUMBERS = 5;

    private const array IN_REVIEW = ['pending', 'in_appeal', 'submitted'];

    public function __construct(private readonly NumberTemplates $templates, private readonly ProviderRegistry $providers) {}

    /**
     * @param  string|null  $chosen  the template the confirmation settings send
     * @return array{status: 'approved'|'in_review'|'rejected'|'none'|'unknown', at: string|null} at: when it was approved, sent for
     *                                                                                            review or refused; null when not known
     */
    public function standing(?string $chosen): array
    {
        $numbers = WhatsAppNumber::query()->where('status', 'active')->orderBy('is_test')->orderBy('created_at')->limit(self::MOST_NUMBERS)->get();
        $ours = ManagedTemplate::query()->whereIn('number_id', $numbers->pluck('id'))->where('status', '<>', 'draft')
            ->orderByDesc('updated_at')->limit(100)->get(['id', 'name', 'category', 'status', 'components', 'submitted_at', 'status_changed_at'])
            ->filter(fn (ManagedTemplate $t): bool => $t->name === $chosen || NumberTemplates::asksToConfirm($t->category, $t->components));

        $approved = $ours->where('status', 'approved')->sortBy('status_changed_at')->first();
        if ($approved !== null) {
            return ['status' => 'approved', 'at' => $approved->status_changed_at?->toIso8601String()];
        }

        [$theirs, $unread] = $this->atTheProvider($numbers->all(), $chosen);
        if (in_array('approved', $theirs, true)) {
            return ['status' => 'approved', 'at' => null];
        }
        $waiting = $ours->whereIn('status', self::IN_REVIEW)->sortByDesc('submitted_at')->first();
        if ($waiting !== null || array_intersect(self::IN_REVIEW, $theirs) !== []) {
            return ['status' => 'in_review', 'at' => $waiting?->submitted_at?->toIso8601String()];
        }
        $refused = $ours->where('status', 'rejected')->sortByDesc('status_changed_at')->first();

        return match (true) {
            $refused !== null => ['status' => 'rejected', 'at' => $refused->status_changed_at?->toIso8601String()],
            $unread => ['status' => 'unknown', 'at' => null],
            default => ['status' => 'none', 'at' => null],
        };
    }

    /**
     * @param  array<WhatsAppNumber>  $numbers
     * @return array{0: list<string>, 1: bool} the statuses of the templates that count, and whether a number couldn't be read
     */
    private function atTheProvider(array $numbers, ?string $chosen): array
    {
        $statuses = [];
        $unread = false;
        $deadline = now()->addSeconds(self::BUDGET_SECONDS);
        foreach ($numbers as $number) {
            $list = $this->templates->recent($number->id);
            if ($list === null) {
                try {
                    if (! $this->providers->for($number->toConnected())->supports(Capability::Templates)) {
                        continue;
                    }
                    if (now()->gte($deadline)) {
                        throw new ProviderRequestFailed('No time left to read the templates.', retryable: true);
                    }
                    $this->templates->fresh($number, $deadline);
                    $list = $this->templates->recent($number->id) ?? [];
                } catch (Throwable $e) {
                    // a checklist never fails over it: "couldn't be checked now"
                    if (! $e instanceof ProviderRequestFailed) {
                        report($e);
                    }
                    $unread = true;

                    continue;
                }
            }
            foreach ($list as $t) {
                if ($t['asks'] || $t['name'] === $chosen) {
                    $statuses[] = $t['status'];
                }
            }
            if (in_array('approved', $statuses, true)) {
                break;
            }
        }

        return [$statuses, $unread];
    }
}
