<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Modules\Campaigns\Application\CampaignDirectory;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Channels\Infrastructure\Models\WebsiteButton;
use Modules\WhatsApp\Application\NumberDirectory;
use Modules\Workspaces\Application\AuditLog;

/**
 * Creating, editing and deleting chat links (#139, #243). The code is made once and never changes, so a printed QR
 * code keeps working; the number and campaign must be this workspace's own (422 on the field otherwise, never another
 * workspace's).
 *
 * @phpstan-type LinkInput array{name?: string, number_id?: string, message?: array{ar?: string|null, en?: string|null}, source?: string|null, utm?: array{source?: string|null, medium?: string|null, campaign?: string|null}, campaign_id?: string|null, active?: bool}
 */
final class ChatLinks
{
    public function __construct(
        private readonly NumberDirectory $numbers,
        private readonly CampaignDirectory $campaigns,
        private readonly AuditLog $audit,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  LinkInput  $data
     *
     * @throws Problem
     */
    public function create(array $data, ?string $actorId): ChatLink
    {
        $max = max(1, (int) config('channels.max_links', 500));
        if (ChatLink::query()->count() >= $max) {
            throw Problem::unprocessable('chat-link-limit', "A workspace can have {$max} chat links. Delete the ones you no longer use.");
        }
        $numberId = $data['number_id'] ?? $this->numbers->defaultNumberId()
            ?? throw Problem::invalid(['number_id' => ['Connect a WhatsApp number first.']]);

        $link = new ChatLink;
        $link->forceFill([
            'id' => (string) Str::uuid7(),
            'name' => trim((string) ($data['name'] ?? '')),
            'number_id' => $numberId,
            'message' => self::message($data['message'] ?? []),
            'source' => $data['source'] ?? null,
            'utm' => self::utm($data['utm'] ?? []),
            'campaign_id' => $data['campaign_id'] ?? null,
            'active' => $data['active'] ?? true,
            'created_by' => $actorId,
        ]);
        $this->check($link);

        for ($try = 1; ; $try++) {
            $link->code = LinkCode::make();
            try {
                $link->save();
                break;
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 3) {
                    throw $e;
                }
            }
        }
        $this->audit->workspace($this->tenant->require(), 'chat_link.created', $actorId, data: ['link_id' => $link->id, 'name' => $link->name]);

        return $link;
    }

    /**
     * @param  LinkInput  $data
     *
     * @throws Problem
     */
    public function update(string $id, array $data, ?string $actorId): ChatLink
    {
        $link = ChatLink::query()->findOrFail($id);
        if (array_key_exists('name', $data)) {
            $link->name = trim((string) $data['name']);
        }
        if (array_key_exists('number_id', $data)) {
            $link->number_id = (string) $data['number_id'];
        }
        if (array_key_exists('message', $data)) {
            $link->message = self::message([...$link->message, ...$data['message']]);
        }
        if (array_key_exists('source', $data)) {
            $link->source = $data['source'];
        }
        if (array_key_exists('utm', $data)) {
            $link->utm = self::utm([...$link->utm, ...$data['utm']]);
        }
        if (array_key_exists('campaign_id', $data)) {
            $link->campaign_id = $data['campaign_id'];
        }
        if (array_key_exists('active', $data)) {
            $link->active = (bool) $data['active'];
        }
        $this->check($link);

        if ($link->isDirty()) {
            $changed = array_keys($link->getDirty());
            $link->save();
            $this->audit->workspace($this->tenant->require(), 'chat_link.updated', $actorId, data: ['link_id' => $link->id, 'name' => $link->name, 'changed' => $changed]);
        }

        return $link;
    }

    /** @throws Problem 409 chat-link-in-use while the website button opens it */
    public function delete(string $id, ?string $actorId): void
    {
        $link = ChatLink::query()->findOrFail($id);
        if (WebsiteButton::query()->where('chat_link_id', $link->id)->exists()) {
            throw Problem::conflict('chat-link-in-use', 'The website button opens this link: pick another link for the button first.');
        }
        $link->delete();
        $this->audit->workspace($this->tenant->require(), 'chat_link.deleted', $actorId, data: ['link_id' => $link->id, 'name' => $link->name]);
    }

    /** @throws Problem */
    private function check(ChatLink $link): void
    {
        $errors = [];
        if ($link->name === '') {
            $errors['name'] = ['Give the link a name.'];
        }
        if (($link->isDirty('number_id') || ! $link->exists) && ! $this->numbers->isActive($link->number_id)) {
            $errors['number_id'] = ['Pick a connected WhatsApp number of this workspace.'];
        }
        if ($link->campaign_id !== null && $link->isDirty('campaign_id') && $this->campaigns->find($link->campaign_id) === null) {
            $errors['campaign_id'] = ['Pick a campaign of this workspace.'];
        }
        if (($link->message['ar'] ?? null) === null && ($link->message['en'] ?? null) === null) {
            $errors['message'] = ['Write the message the customer sends, in Arabic or English.'];
        }
        if ($errors !== []) {
            throw Problem::invalid($errors);
        }
    }

    /**
     * @param  array{ar?: string|null, en?: string|null}  $message
     * @return array{ar: string|null, en: string|null}
     */
    private static function message(array $message): array
    {
        $clean = fn (?string $t): ?string => $t === null || trim($t) === '' ? null : trim($t);

        return ['ar' => $clean($message['ar'] ?? null), 'en' => $clean($message['en'] ?? null)];
    }

    /**
     * @param  array{source?: string|null, medium?: string|null, campaign?: string|null}  $utm
     * @return array{source: string|null, medium: string|null, campaign: string|null}
     */
    private static function utm(array $utm): array
    {
        $clean = fn (?string $t): ?string => $t === null || trim($t) === '' ? null : trim($t);

        return ['source' => $clean($utm['source'] ?? null), 'medium' => $clean($utm['medium'] ?? null), 'campaign' => $clean($utm['campaign'] ?? null)];
    }
}
