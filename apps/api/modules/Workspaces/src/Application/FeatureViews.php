<?php

declare(strict_types=1);

namespace Modules\Workspaces\Application;

use App\Support\Features\Decision;
use App\Support\Features\Features;
use App\Support\Features\Registry;
use App\Support\Features\Rule;
use App\Support\Features\WorkspacePlans;
use App\Support\Http\Problem;
use App\Support\Sharding\Catalog;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Modules\Workspaces\Domain\FeatureNames;
use Modules\Workspaces\Infrastructure\Notifications\FeatureNoticeMail;
use stdClass;

/**
 * What sellers see of feature flags v2 (FLAGS.md, "What sellers get"): per feature, `on`, `locked` (in a bigger plan),
 * `coming_soon` or absent (hidden), the plan that includes it, the release's label (beta, pilot), new since, and this
 * person's marks (seen, "tell me", "ask the owner"); and the owner's "hide from my team" (display only: nothing stops).
 * Never the rule, the percent, the reason, other customers or a hidden feature. The server's gate decides; this is only
 * what the screens show.
 */
final class FeatureViews
{
    /** A feature counts as new this many days after it turned on, until the person opens it. */
    public const int NEW_DAYS = 14;

    /** One "ask the owner" email per person and feature in this many days. */
    public const int UPGRADE_EVERY_DAYS = 7;

    public function __construct(private readonly TenantContext $context, private readonly WorkspacePlans $plans) {}

    /** @return list<array<string, mixed>> the features a seller may know about, for this person */
    public function items(string $workspaceId, string $userId): array
    {
        $decisions = Features::decideAll($workspaceId);
        $rules = Registry::rules();
        $state = Features::state($workspaceId);
        $marks = $this->marks($workspaceId, $userId);
        $order = $this->plans->offered();
        $names = $this->plans->names();
        $newAfter = CarbonImmutable::now()->subDays(self::NEW_DAYS)->getTimestamp();

        $items = [];
        foreach ($decisions as $feature => $decision) {
            $rule = $rules[$feature] ?? null;
            $view = self::view($decision, $rule);
            if ($view === null) {
                continue;
            }
            $since = $decision->on && $decision->since !== null && (Registry::ts($decision->since) ?? 0) >= $newAfter ? $decision->since : null;
            $override = $state['overrides'][$feature] ?? null;
            $plan = $view === 'locked' ? self::cheapest($rule->plans ?? [], $order) : null;
            $items[] = [
                'feature' => $feature,
                'view' => $view,
                'badge' => $view === 'on' && $rule !== null && in_array($rule->stage, ['pilot', 'beta'], true) ? $rule->stage : null,
                'plan' => $plan,
                'plan_names' => $plan === null ? null : ($names[$plan] ?? null), // as on the pricing page, to show next to the lock
                'expected_at' => $view === 'coming_soon' && $rule?->expectedAt !== null ? gmdate('Y-m-d\TH:i:s\Z', $rule->expectedAt) : null,
                'until' => $decision->rule === Decision::OVERRIDE && $decision->on && $override !== null && $override['ends_at'] !== null ? gmdate('Y-m-d\TH:i:s\Z', $override['ends_at']) : null,
                'new_since' => $since,
                'seen' => isset($marks['seen'][$feature]),
                'notify' => isset($marks['notify'][$feature]),
                'upgrade_requested' => isset($marks['upgrade'][$feature]),
                'hidden_for_team' => isset($marks['hidden'][$feature]),
                'can_hide' => ! in_array($feature, FeatureNames::ALWAYS_SHOWN, true),
            ];
        }

        return $items;
    }

    /** "Seen": the New dot goes. */
    public function seen(string $workspaceId, string $userId, string $feature): void
    {
        $this->visible($workspaceId, $userId, $feature);
        $this->mark($workspaceId, $userId, $feature, 'seen');
    }

    /** "Tell me when it's ready": one email, once, when it turns on for this shop. */
    public function notify(string $workspaceId, string $userId, string $feature): void
    {
        $item = $this->visible($workspaceId, $userId, $feature);
        if ($item['view'] !== 'coming_soon') {
            throw Problem::conflict('feature-not-coming', 'Only a feature that is coming soon can be followed.');
        }
        // told once before (it was on, then off again): asking again starts a new wait
        $this->context->run($workspaceId, fn () => Catalog::table('workspaces_feature_marks')->where('workspace_id', $workspaceId)
            ->where('user_id', $userId)->where('feature', $feature)->where('kind', 'notify')->whereNotNull('notified_at')->update(['notified_at' => null]));
        $this->mark($workspaceId, $userId, $feature, 'notify');
    }

    /** "Ask the owner to upgrade": an email to the owners, at most once a week per person and feature. Returns whether one was sent. */
    public function askOwner(string $workspaceId, string $userId, string $feature, string $url): bool
    {
        $item = $this->visible($workspaceId, $userId, $feature);
        if ($item['view'] !== 'locked') {
            throw Problem::conflict('feature-not-locked', 'Only a feature in a bigger plan can be asked for.');
        }
        $owners = Catalog::table('workspaces_members')->where('workspace_id', $workspaceId)->where('role', 'owner')->pluck('user_id')->map(fn ($id): string => (string) $id)->all();
        if (in_array($userId, $owners, true)) {
            throw Problem::conflict('owner-can-upgrade', 'Owners change the plan themselves.');
        }

        return $this->context->run($workspaceId, function () use ($workspaceId, $userId, $feature, $url, $owners, $item): bool {
            return Catalog::transaction(function () use ($workspaceId, $userId, $feature, $url, $owners, $item): bool {
                $last = Catalog::table('workspaces_feature_marks')->where('workspace_id', $workspaceId)->where('user_id', $userId)
                    ->where('feature', $feature)->where('kind', 'upgrade')->lockForUpdate()->value('created_at');
                if ($last !== null && self::askedLately((string) $last)) {
                    return false;
                }
                Catalog::table('workspaces_feature_marks')->upsert(
                    [['id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'user_id' => $userId, 'feature' => $feature, 'kind' => 'upgrade', 'created_at' => now(), 'notified_at' => now()]],
                    ['workspace_id', 'feature', 'kind', 'user_id'], ['created_at', 'notified_at'],
                );
                $name = (string) Catalog::table('workspaces')->where('id', $workspaceId)->value('name');
                $asker = (string) Catalog::table('users')->where('id', $userId)->value('name');
                $emails = Catalog::table('users')->whereIn('id', $owners)->whereNull('suspended_at')->pluck('email')->all();
                foreach (app(MailRecipients::class)->of($workspaceId, $emails) as $to) {
                    Notification::route('mail', $to->email)->notify((new FeatureNoticeMail('upgrade', $feature, $name, $url, $asker, is_string($item['plan']) ? $item['plan'] : null))->to($to->name, $to->locale));
                }

                return true;
            });
        });
    }

    /** The owner hides a feature from the team (display only), or shows it again. Audited in the workspace log. */
    public function setHidden(string $workspaceId, string $userId, string $feature, bool $hidden, AuditLog $audit): void
    {
        $item = $this->visible($workspaceId, $userId, $feature);
        if (! $item['can_hide']) {
            throw Problem::unprocessable('feature-always-shown', 'The inbox, orders and confirmation are always shown.');
        }
        if ($item['hidden_for_team'] === $hidden) {
            return;
        }
        $this->context->run($workspaceId, function () use ($workspaceId, $userId, $feature, $hidden, $audit): void {
            Catalog::transaction(function () use ($workspaceId, $userId, $feature, $hidden, $audit): void {
                if ($hidden) {
                    Catalog::table('workspaces_feature_marks')->insertOrIgnore(['id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'user_id' => null, 'feature' => $feature, 'kind' => 'hidden', 'created_at' => now()]);
                } else {
                    Catalog::table('workspaces_feature_marks')->where('workspace_id', $workspaceId)->whereNull('user_id')->where('feature', $feature)->where('kind', 'hidden')->delete();
                }
                $audit->workspace($workspaceId, $hidden ? 'workspace.feature_hidden' : 'workspace.feature_shown', $userId, null, ['feature' => $feature]);
            });
        });
    }

    /**
     * Notices for "tell me" marks whose feature is now on for the shop (the scheduler, every minute, as the system):
     * one email per mark, marked as sent in the same transaction. In pages of $limit through every waiting mark: those
     * waiting for a feature that isn't on never hold up the others.
     */
    public function sendReadyNotices(string $url, int $limit = 500): int
    {
        $sent = 0;
        $after = null;
        do {
            /** @var list<stdClass> $waiting */
            $waiting = Catalog::select('select id, workspace_id, feature from workspaces_feature_waiting(?, ?)', [$after, $limit]);
            $sent += $this->sendReady($waiting, $url);
            $after = $waiting === [] ? null : (string) $waiting[count($waiting) - 1]->id;
        } while (count($waiting) === $limit);

        return $sent;
    }

    /** @param  list<stdClass>  $waiting */
    private function sendReady(array $waiting, string $url): int
    {
        $sent = 0;
        foreach ($waiting as $mark) {
            $workspaceId = (string) $mark->workspace_id;
            if (! in_array((string) $mark->feature, Features::known(), true) || ! Features::enabled((string) $mark->feature, $workspaceId)) {
                continue;
            }
            $this->context->run($workspaceId, function () use ($mark, $workspaceId, $url, &$sent): void {
                Catalog::transaction(function () use ($mark, $workspaceId, $url, &$sent): void {
                    $userId = Catalog::table('workspaces_feature_marks')->where('id', $mark->id)->whereNull('notified_at')->lockForUpdate()->value('user_id');
                    $claimed = $userId === null ? 0 : Catalog::table('workspaces_feature_marks')->where('id', $mark->id)->update(['notified_at' => now()]);
                    // still a member, not suspended: someone who left the team is not told about its shop
                    $email = Catalog::table('users as u')->join('workspaces_members as m', 'm.user_id', '=', 'u.id')
                        ->where('m.workspace_id', $workspaceId)->where('u.id', (string) $userId)->whereNull('u.suspended_at')->value('u.email');
                    if ($claimed === 1 && $email !== null) {
                        $name = (string) Catalog::table('workspaces')->where('id', $workspaceId)->value('name');
                        foreach (app(MailRecipients::class)->of($workspaceId, [$email]) as $to) {
                            Notification::route('mail', $to->email)->notify((new FeatureNoticeMail('ready', (string) $mark->feature, $name, $url))->to($to->name, $to->locale));
                        }
                        $sent++;
                    }
                });
            });
        }

        return $sent;
    }

    /** What a seller sees when it is off: null when they don't see it at all. */
    public static function view(Decision $decision, ?Rule $rule): ?string
    {
        if ($decision->on) {
            return 'on';
        }
        // no rule (today's flags), stopped for everyone, or turned off on this workspace by staff: simply absent
        if ($rule === null || in_array($decision->rule, [Decision::EMERGENCY, Decision::OVERRIDE], true)) {
            return null;
        }

        // already in its plan, waiting for a step or a need: no plan would open it, so it isn't shown as locked
        if ($rule->sellerView === 'locked' && in_array($decision->rule, [Decision::WAITING, Decision::NEEDS], true)) {
            return null;
        }

        return $rule->sellerView === 'hidden' ? null : $rule->sellerView;
    }

    /**
     * @param  list<string>  $plans
     * @param  list<string>  $order  cheapest first
     */
    private static function cheapest(array $plans, array $order): ?string
    {
        foreach ($order as $key) {
            if (in_array($key, $plans, true)) {
                return $key;
            }
        }

        return null;
    }

    private static function askedLately(string $at): bool
    {
        return CarbonImmutable::parse($at)->greaterThan(CarbonImmutable::now()->subDays(self::UPGRADE_EVERY_DAYS));
    }

    /** @return array<string, mixed> the feature as this person sees it; 404 when they don't see it */
    private function visible(string $workspaceId, string $userId, string $feature): array
    {
        foreach ($this->items($workspaceId, $userId) as $item) {
            if ($item['feature'] === $feature) {
                return $item;
            }
        }
        throw Problem::notFound('unknown-feature', 'Unknown feature.');
    }

    private function mark(string $workspaceId, string $userId, string $feature, string $kind): void
    {
        $this->context->run($workspaceId, fn () => Catalog::table('workspaces_feature_marks')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'workspace_id' => $workspaceId, 'user_id' => $userId, 'feature' => $feature, 'kind' => $kind, 'created_at' => now(),
        ]));
    }

    /** @return array<string, array<string, true>> kind => feature => true (this person's, and the workspace's hidden ones) */
    private function marks(string $workspaceId, string $userId): array
    {
        $rows = $this->context->run($workspaceId, fn () => Catalog::table('workspaces_feature_marks')->where('workspace_id', $workspaceId)
            ->where(fn ($q) => $q->where('user_id', $userId)->orWhereNull('user_id'))->get(['feature', 'kind', 'created_at', 'notified_at']));
        $marks = ['seen' => [], 'notify' => [], 'upgrade' => [], 'hidden' => []];
        foreach ($rows as $row) {
            if ($row->kind === 'notify' && $row->notified_at !== null) {
                continue; // told already
            }
            if ($row->kind === 'upgrade' && ! self::askedLately((string) $row->created_at)) {
                continue; // the owners can be asked again
            }
            $marks[(string) $row->kind][(string) $row->feature] = true;
        }

        return $marks;
    }
}
