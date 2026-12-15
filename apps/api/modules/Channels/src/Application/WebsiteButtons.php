<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Channels\Infrastructure\Models\WebsiteButton;
use Modules\Workspaces\Application\AuditLog;

/**
 * The website chat button (#139): one per workspace, opening one of its chat links. Its public key (the script's
 * address) is made on the first save and never changes.
 *
 * @phpstan-type ButtonInput array{enabled?: bool, chat_link_id: string, position?: string, colour?: string, greeting?: array{ar?: string|null, en?: string|null}, language?: string}
 */
final class WebsiteButtons
{
    public const int KEY_LENGTH = 16;

    public function __construct(private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

    /** @return array<string, mixed> */
    public function show(): array
    {
        return self::present(WebsiteButton::query()->first());
    }

    /**
     * @param  ButtonInput  $data
     * @return array<string, mixed>
     *
     * @throws Problem
     */
    public function save(array $data, ?string $actorId): array
    {
        if (! ChatLink::query()->whereKey($data['chat_link_id'])->exists()) {
            throw Problem::invalid(['chat_link_id' => ['Pick a chat link of this workspace.']]);
        }
        $button = WebsiteButton::query()->first() ?? new WebsiteButton(['key' => LinkCode::make(self::KEY_LENGTH)]);
        $greeting = $data['greeting'] ?? $button->greeting ?? [];
        $clean = fn (mixed $t): ?string => is_string($t) && trim($t) !== '' ? trim($t) : null;
        $button->fill([
            'chat_link_id' => $data['chat_link_id'],
            'enabled' => $data['enabled'] ?? $button->enabled ?? true,
            'position' => $data['position'] ?? $button->position ?? 'right',
            'colour' => $data['colour'] ?? $button->colour ?? 'green',
            'greeting' => ['ar' => $clean($greeting['ar'] ?? null), 'en' => $clean($greeting['en'] ?? null)],
            'language' => $data['language'] ?? $button->language ?? 'auto',
        ]);
        if ($button->isDirty() || ! $button->exists) {
            $changed = array_keys($button->getDirty());
            $button->save();
            $this->audit->workspace($this->tenant->require(), 'website_button.saved', $actorId, data: ['changed' => $changed]);
        }

        return self::present($button);
    }

    /** @return array<string, mixed> */
    private static function present(?WebsiteButton $b): array
    {
        $script = $b === null ? null : ChatLinkPresenter::shortUrl('w/'.$b->key.'.js');

        return [
            'configured' => $b !== null,
            'enabled' => $b->enabled ?? false,
            'chat_link_id' => $b?->chat_link_id,
            'position' => $b->position ?? 'right',
            'colour' => $b->colour ?? 'green',
            'greeting' => ['ar' => $b?->greeting['ar'] ?? null, 'en' => $b?->greeting['en'] ?? null],
            'language' => $b->language ?? 'auto',
            'script_url' => $script,
            'snippet' => $script === null ? null : '<script src="'.$script.'" async></script>',
            'updated_at' => $b?->updated_at?->toIso8601String(),
        ];
    }
}
