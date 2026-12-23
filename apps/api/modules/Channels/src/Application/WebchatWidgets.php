<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;
use Modules\Channels\Domain\AllowedOrigin;
use Modules\Channels\Domain\Channel;
use Modules\Channels\Domain\LinkCode;
use Modules\Channels\Infrastructure\Models\Account;
use Modules\Channels\Infrastructure\Models\ChatLink;
use Modules\Workspaces\Application\AuditLog;

/**
 * Website chat widgets (#275): each is an account of kind `webchat` whose public key (16 characters, random) the
 * seller's site uses. It answers only the websites listed in `allowed_origins` (exact scheme, host and port), and its
 * "continue on WhatsApp" opens the chosen chat link's number.
 */
final class WebchatWidgets
{
    public const int KEY_LENGTH = 16;

    public const int MAX_ORIGINS = 10;

    public function __construct(private readonly TenantContext $tenant, private readonly AuditLog $audit) {}

    /** @return array<string, mixed> */
    public static function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:1', 'max:80'],
            'allowed_origins' => [$required, 'array', 'min:1', 'max:'.self::MAX_ORIGINS],
            'allowed_origins.*' => ['string', 'max:200'],
            'chat_link_id' => ['sometimes', 'nullable', 'uuid'],
            'greeting' => ['sometimes', 'array:ar,en'],
            'greeting.ar' => ['sometimes', 'nullable', 'string', 'max:200'],
            'greeting.en' => ['sometimes', 'nullable', 'string', 'max:200'],
            // the shop's logo in the widget (A15): a picture on the seller's own site or store
            'logo_url' => ['sometimes', 'nullable', 'string', 'max:500', 'url:https'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?string $userId): Account
    {
        if (Account::query()->where('kind', Channel::Webchat->value)->where('status', 'active')->count() >= (int) config('channels.webchat.max_widgets', 10)) {
            throw Problem::conflict('webchat-widget-limit', 'This workspace has as many website chat widgets as it can.');
        }
        $account = Account::query()->create([
            'kind' => Channel::Webchat,
            'external_id' => LinkCode::make(self::KEY_LENGTH),
            'name' => trim((string) $data['name']),
            'settings' => $this->settings($data, []),
            'status' => 'active',
            'connected_by' => $userId,
            'connected_at' => now(),
        ]);
        $this->audit->workspace($this->tenant->require(), 'channels.webchat_created', $userId, data: ['account_id' => $account->id, 'name' => $account->name]);

        return $account;
    }

    /** @param array<string, mixed> $data */
    public function update(string $id, array $data, ?string $userId): Account
    {
        $account = Account::query()->where('kind', Channel::Webchat->value)->where('status', 'active')->find($id) ?? throw Problem::notFound();
        if (isset($data['name'])) {
            $account->name = trim((string) $data['name']);
        }
        $account->settings = $this->settings($data, $account->settings);
        $account->save();
        $this->audit->workspace($this->tenant->require(), 'channels.webchat_updated', $userId, data: ['account_id' => $account->id, 'name' => $account->name]);

        return $account;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private function settings(array $data, array $current): array
    {
        $settings = $current;
        if (array_key_exists('allowed_origins', $data)) {
            $origins = [];
            foreach ((array) $data['allowed_origins'] as $i => $origin) {
                try {
                    $origins[] = AllowedOrigin::normalise((string) $origin);
                } catch (InvalidArgumentException $e) {
                    throw Problem::invalid(["allowed_origins.{$i}" => [$e->getMessage()]]);
                }
            }
            $settings['allowed_origins'] = array_values(array_unique($origins));
        }
        if (array_key_exists('chat_link_id', $data)) {
            $link = $data['chat_link_id'];
            if ($link !== null && ! ChatLink::query()->whereKey($link)->exists()) {
                throw Problem::invalid(['chat_link_id' => ['Not a chat link of this workspace.']]);
            }
            $settings['chat_link_id'] = $link;
        }
        if (array_key_exists('greeting', $data)) {
            $g = (array) $data['greeting'];
            $settings['greeting'] = ['ar' => self::text($g['ar'] ?? null), 'en' => self::text($g['en'] ?? null)];
        }
        if (array_key_exists('logo_url', $data)) {
            $settings['logo_url'] = self::text($data['logo_url']);
        }
        if (array_key_exists('enabled', $data)) {
            $settings['enabled'] = (bool) $data['enabled'];
        }
        $settings['enabled'] ??= true;

        return $settings;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
