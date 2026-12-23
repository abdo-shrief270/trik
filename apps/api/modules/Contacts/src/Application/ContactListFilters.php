<?php

declare(strict_types=1);

namespace Modules\Contacts\Application;

use App\Support\Http\Problem;
use App\Support\Privacy\PersonalDataMask;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Validation\Rule;
use Modules\Contacts\Domain\ConsentPurpose;
use Modules\Contacts\Domain\ConsentStatus;
use Modules\Contacts\Domain\ValueTier;
use Modules\Inbox\Application\ConversationSegmentConditions;
use Modules\Orders\Application\CustomerValueFilters;
use Modules\Risk\Application\CustomerRisk;
use Modules\WhatsApp\Domain\PhoneNumber;
use Modules\Workspaces\Application\WorkspaceLocale;

/**
 * The contacts list's filters (#91, #555), shared with the export (which stores them and applies them in the queue):
 * `phone` (a prefix, needs contacts.pii.view, #85), `blocked`, `q` (a name, or a phone prefix for those who see phones:
 * ContactDirectory::search, the 200 newest matches), `tier` (value tier), `flag` (`manual`, `refusals`,
 * `high_risk_order` or `any`), `tag` (an inbox tag on the customer's conversation, W10) and `consent[marketing]` / `consent[utility]` (`granted`, `revoked`, `none`: the latest
 * entry of the ledger). Each is a condition on contacts_contacts, so the keyset page stays one query; the order- and
 * consent-based ones are `[not] in` a set computed once per query (a subplan: CustomerValueFilters::once()) (one pass over the workspace's orders or
 * consents, joined), never a subquery per contact (CustomerValueFilters).
 */
final class ContactListFilters
{
    public const array FLAGS = ['manual', 'refusals', 'high_risk_order', 'any'];

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly ContactDirectory $directory,
        private readonly CustomerValueFilters $values,
        private readonly CustomerRisk $risk,
        private readonly ConversationSegmentConditions $tags,
    ) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $state = Rule::in(array_map(fn (ConsentStatus $s): string => $s->value, ConsentStatus::cases()));

        return [
            'phone' => ['sometimes', 'string', 'max:40'],
            'q' => ['sometimes', 'string', 'min:2', 'max:100'],
            'tier' => ['sometimes', Rule::enum(ValueTier::class)],
            'flag' => ['sometimes', Rule::in(self::FLAGS)],
            'tag' => ['sometimes', 'uuid'],
            'consent' => ['sometimes', 'array:marketing,utility'],
            'consent.marketing' => ['sometimes', $state],
            'consent.utility' => ['sometimes', $state],
        ];
    }

    /**
     * The validated request as stored filters (the export keeps them): the phone as its digit prefix, `q` as the
     * matching contact ids (found now, with the reader's own masking rule). `blocked` is the caller's (the list takes
     * `blocked=1`, the export true or false).
     *
     * @param  array<string, mixed>  $data
     * @return array{phone?: string, blocked?: bool, q?: string, ids?: list<string>, tier?: string, flag?: string, tag?: string, consent?: array<string, string>}
     */
    public function normalize(array $data): array
    {
        $filters = [];
        if (isset($data['phone']) && is_string($data['phone']) && trim($data['phone']) !== '') {
            PersonalDataMask::guardPhoneSearch(); // #85: a prefix search would unmask the number digit by digit
            $filters['phone'] = PhoneNumber::searchPrefix($data['phone'], WorkspaceLocale::localCallingCode())
                ?? throw Problem::invalid(['phone' => ['Type at least 4 digits of the phone number.']]);
        }
        if (isset($data['q']) && is_string($data['q']) && trim($data['q']) !== '') {
            $filters['q'] = trim($data['q']); // shown with an export; the matches are what filters
            $filters['ids'] = $this->directory->search($filters['q'], 200);
        }
        foreach (['tier', 'flag', 'tag'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $filters[$key] = $data[$key];
            }
        }
        $consent = array_intersect_key(is_array($data['consent'] ?? null) ? $data['consent'] : [], ['marketing' => true, 'utility' => true]);
        if ($consent !== []) {
            $filters['consent'] = array_map('strval', $consent);
        }

        return $filters;
    }

    /** @param array{phone?: string, blocked?: bool, q?: string, ids?: list<string>, tier?: string, flag?: string, tag?: string, consent?: array<string, string>} $filters */
    public function apply(Builder $query, array $filters): Builder
    {
        $table = 'contacts_contacts';
        $id = "{$table}.id";
        $where = function (array $condition) use ($query): void {
            $query->whereRaw(new Expression($condition[0]), $condition[1]); // built here from fixed SQL; values are bindings
        };

        if (isset($filters['phone'])) {
            // a byte-wise range, not `like`: under row-level security only leakproof operators reach the index
            // (contacts_contacts_phone_prefix_idx); digits only, so `:` (the byte after `9`) closes the range
            $query->whereRaw("{$table}.phone ~>=~ ? and {$table}.phone ~<~ ?", [$filters['phone'], $filters['phone'].':']);
        }
        if (array_key_exists('blocked', $filters)) {
            $filters['blocked'] ? $query->whereNotNull("{$table}.blocked_at") : $query->whereNull("{$table}.blocked_at");
        }
        if (isset($filters['ids'])) {
            $query->whereIn($id, $filters['ids']);
        }
        if (isset($filters['tier'])) {
            $where($this->values->tier($filters['tier'], $id, (int) config('contacts.value.regular_orders', 2), (int) config('contacts.value.vip_orders', 5), (int) config('contacts.value.vip_value', 500_000)));
        }
        if (isset($filters['flag'])) {
            $conditions = [];
            if (in_array($filters['flag'], ['manual', 'any'], true)) {
                $conditions[] = ["{$table}.flagged_at is not null", []];
            }
            if (in_array($filters['flag'], ['refusals', 'any'], true)) {
                $conditions[] = $this->values->refusals($id, (int) config('contacts.flags.refusals', 2), (float) config('contacts.flags.refusal_rate', 0.5), (int) config('contacts.flags.min_finished', 2));
            }
            $threshold = in_array($filters['flag'], ['high_risk_order', 'any'], true) ? $this->risk->threshold() : null;
            if ($threshold !== null) {
                $conditions[] = $this->values->riskyOpenOrder($id, $threshold);
            }
            $conditions = $conditions === [] ? [['false', []]] : $conditions; // high risk with the risk feature off: nobody
            $where(['('.implode(' or ', array_column($conditions, 0)).')', array_merge(...array_column($conditions, 1))]);
        }
        if (isset($filters['tag'])) {
            // W10: customers whose conversation carries the tag (a set computed once, inbox_conversation_tags_tag_idx)
            $where($this->tags->tag(true, strtolower($filters['tag']), $id, false)); // already `coalesce(x in (...), false)`
        }
        foreach ($filters['consent'] ?? [] as $purpose => $state) {
            $p = ConsentPurpose::from($purpose);
            // the latest entry per contact, computed once (contacts_consents_current_idx): never a subquery per row
            $latest = "select distinct on (k.contact_id) k.contact_id, k.status from contacts_consents k where k.workspace_id = ?::uuid and k.channel = 'whatsapp'"
                .' and k.purpose = ? order by k.contact_id, k.id desc';
            $where($state === ConsentStatus::None->value
                ? [CustomerValueFilters::once("{$id} in (select s.contact_id from ({$latest}) s where s.status <> 'none')", true), [$this->tenant->require(), $p->value]]
                : [CustomerValueFilters::once("{$id} in (select s.contact_id from ({$latest}) s where s.status = ?)"), [$this->tenant->require(), $p->value, $state]]);
        }

        return $query;
    }
}
