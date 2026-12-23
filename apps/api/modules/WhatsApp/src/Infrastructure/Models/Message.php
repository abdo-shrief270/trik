<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Models;

use App\Support\Privacy\PersonalDataMask;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\WhatsApp\Domain\Direction;
use Modules\WhatsApp\Domain\MessageStatus;

/**
 * Message log per number, both directions. Inbound rows are unique per provider message id,
 * which makes webhook redelivery harmless.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $number_id
 * @property Direction $direction
 * @property string|null $provider_message_id
 * @property string $contact_phone
 * @property string $type
 * @property array<string, mixed> $body
 * @property MessageStatus $status
 * @property array<string, mixed>|null $error
 * @property int $attempts
 * @property Carbon|null $sent_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $read_at
 * @property Carbon|null $failed_at
 * @property Carbon|null $received_at
 * @property Carbon|null $created_at
 * @property string|null $sent_by
 * @property bool $automatic sent by Trik on its own (welcome and away messages)
 * @property string|null $api_key_id the developer API key that sent it (public API messages and one-time codes)
 */
final class Message extends Model
{
    /** Message types that carry a file (#65). */
    public const MEDIA_TYPES = ['image', 'video', 'audio', 'document', 'sticker'];

    use BelongsToWorkspace;
    use HasUuids;

    protected $table = 'whatsapp_messages';

    protected $guarded = ['id', 'workspace_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'direction' => Direction::class,
            'status' => MessageStatus::class,
            'body' => 'array',
            'error' => 'array',
            'attempts' => 'integer',
            'automatic' => 'boolean',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $attachments  stored files by id (MediaLibrary::summaries)
     * @param  array<string, array<string, mixed>>  $quoted  this customer's messages by provider id (quoted replies, reactions)
     * @return array<string, mixed>
     */
    public function toApi(array $attachments = [], array $quoted = []): array
    {
        $target = $this->quotedProviderId();

        return [
            'id' => $this->id,
            'channel' => 'whatsapp', // WP26: the inbox lists other channels' messages beside these
            'account_id' => null,
            'number_id' => $this->number_id,
            'direction' => $this->direction->value,
            'provider_message_id' => $this->provider_message_id,
            'contact_phone' => PersonalDataMask::phone($this->contact_phone), // #85
            'type' => $this->type,
            'status' => $this->status->value,
            'error' => $this->error,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            'received_at' => $this->received_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'sent_by' => $this->sent_by,
            'automatic' => (bool) $this->automatic,
            'tag' => null,
            'content' => $this->content(),
            'attachment' => $this->attachment($attachments),
            'quoted' => $target === null ? null : ($quoted[$target] ?? ['id' => null, 'provider_message_id' => $target, 'direction' => null, 'type' => null, 'preview' => null]),
        ];
    }

    /** The stored file's id (#65): an outbound upload, or an inbound file once downloaded. */
    public function attachmentId(): ?string
    {
        $id = $this->body['attachment_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    /** The provider id of the message this one quotes or reacts to. */
    public function quotedProviderId(): ?string
    {
        $body = $this->body;
        $id = $this->direction === Direction::Inbound
            ? ($this->type === 'reaction' ? data_get($body, 'raw.reaction.message_id') : ($body['context_message_id'] ?? null))
            : ($this->type === 'reaction' ? data_get($body, 'reaction.message_id') : data_get($body, 'context.message_id'));

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * The file a message carries (#65): the stored file when there is one, else why there isn't (an inbound file still
     * downloading, expired at the provider, over the limit, or the `media` flag off: `not_downloaded`).
     *
     * @param  array<string, array<string, mixed>>  $attachments
     * @return array<string, mixed>|null
     */
    private function attachment(array $attachments): ?array
    {
        $id = $this->attachmentId();
        if ($id !== null && isset($attachments[$id])) {
            return $attachments[$id];
        }
        if (! in_array($this->type, self::MEDIA_TYPES, true) || ($this->direction === Direction::Outbound && $id === null)) {
            return null;
        }
        $body = $this->body;

        return [
            'id' => $id, 'kind' => $this->type, 'status' => is_string($body['attachment_status'] ?? null) ? $body['attachment_status'] : 'not_downloaded',
            'mime_type' => is_string($body['mime_type'] ?? null) ? $body['mime_type'] : null, 'size' => null,
            'filename' => is_string(data_get($body, 'raw.document.filename')) ? data_get($body, 'raw.document.filename') : null,
            'source' => $this->direction === Direction::Inbound ? 'inbound' : 'upload', 'voice' => data_get($body, 'raw.audio.voice') === true,
            'sent_as' => $this->type, 'created_at' => null,
        ];
    }

    /**
     * What the message says, without transport details: for inbound messages the parsed fields
     * (text, media id, reply id…, never the raw provider payload); for outbound ones the Cloud API
     * content object (text, template, interactive or media).
     *
     * @return array<string, mixed>
     */
    public function content(): array
    {
        $body = $this->body;

        if ($this->direction === Direction::Inbound) {
            $raw = is_array($body['raw'] ?? null) ? $body['raw'] : [];
            unset($body['raw'], $body['attachment_status']);

            return [...$body, ...array_filter([
                'location' => $this->type === 'location' ? self::location($raw['location'] ?? null) : null,
                'contacts' => $this->type === 'contacts' ? self::contacts($raw['contacts'] ?? null) : null,
                'reaction' => $this->type === 'reaction' ? ['emoji' => is_string(data_get($raw, 'reaction.emoji')) ? data_get($raw, 'reaction.emoji') : '', 'message_id' => data_get($raw, 'reaction.message_id')] : null,
                'reply' => is_string($body['reply_id'] ?? null) ? array_filter([
                    'id' => $body['reply_id'],
                    'title' => data_get($raw, 'interactive.button_reply.title') ?? data_get($raw, 'interactive.list_reply.title') ?? data_get($raw, 'button.text'),
                    'description' => data_get($raw, 'interactive.list_reply.description'),
                ], fn ($v) => is_string($v)) : null,
            ], fn ($v) => $v !== null)];
        }

        return array_diff_key($body, array_flip(['messaging_product', 'recipient_type', 'to', 'attachment_id']));
    }

    /** @return array{latitude: float, longitude: float, name: string|null, address: string|null, url: string|null}|null */
    private static function location(mixed $loc): ?array
    {
        if (! is_array($loc) || ! is_numeric($loc['latitude'] ?? null) || ! is_numeric($loc['longitude'] ?? null)) {
            return null;
        }
        $str = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim($v), 0, 300) : null;

        return ['latitude' => (float) $loc['latitude'], 'longitude' => (float) $loc['longitude'], 'name' => $str($loc['name'] ?? null),
            'address' => $str($loc['address'] ?? null), 'url' => $str($loc['url'] ?? null)];
    }

    /**
     * Contact cards the customer shared: names, phones (masked like the customer's own without `contacts.pii.view`,
     * #85) and emails (masked the same way).
     *
     * @return list<array{name: string|null, phones: list<array{phone: string|null, type: string|null}>, emails: list<string|null>, organization: string|null}>|null
     */
    private static function contacts(mixed $cards): ?array
    {
        if (! is_array($cards)) {
            return null;
        }
        $out = [];
        foreach (array_slice(array_filter($cards, 'is_array'), 0, 20) as $card) {
            $name = data_get($card, 'name.formatted_name') ?? data_get($card, 'name.first_name');
            $out[] = [
                'name' => is_string($name) ? mb_substr($name, 0, 200) : null,
                'phones' => array_values(array_map(fn (array $p): array => [
                    'phone' => PersonalDataMask::phone(is_string($p['wa_id'] ?? null) ? $p['wa_id'] : (is_string($p['phone'] ?? null) ? $p['phone'] : null)),
                    'type' => is_string($p['type'] ?? null) ? $p['type'] : null,
                ], array_slice(array_filter(is_array($card['phones'] ?? null) ? $card['phones'] : [], 'is_array'), 0, 10))),
                'emails' => array_values(array_map(fn (array $e): ?string => PersonalDataMask::email(is_string($e['email'] ?? null) ? $e['email'] : null),
                    array_slice(array_filter(is_array($card['emails'] ?? null) ? $card['emails'] : [], 'is_array'), 0, 10))),
                'organization' => is_string(data_get($card, 'org.company')) ? mb_substr((string) data_get($card, 'org.company'), 0, 200) : null,
            ];
        }

        return $out;
    }
}
