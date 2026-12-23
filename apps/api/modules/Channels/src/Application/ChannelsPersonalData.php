<?php

declare(strict_types=1);

namespace Modules\Channels\Application;

use App\Support\Privacy\DataSubject;
use App\Support\Privacy\PersonalDataSource;
use Illuminate\Support\Facades\DB;
use Modules\Channels\Infrastructure\Models\ChannelMessage;
use Modules\Channels\Infrastructure\Models\Identity;
use Modules\Contacts\Application\ContactDirectory;

/**
 * Messenger, Instagram and website chat people in privacy requests (#293, WP26). The export lists only the people a
 * person on the team linked to the customer (confirmed), with their messages: a person merely suggested by a WhatsApp
 * hand-off may be someone else (a shared phone, a typo), so their messages are never handed to the requester (#586).
 * A direct erasure (`erase`) deletes the linked people with their messages, conversations and hand-offs (foreign keys
 * cascade) and forgets the suggestions and the hand-offs' link to the customer. A store's request leaves them.
 * Comments are not linked to customers (Meta gives no phone), so they are not reached.
 */
final class ChannelsPersonalData implements PersonalDataSource
{
    public const int MAX_MESSAGES = 5000;

    /** Customers per erasure statement. */
    private const int ERASE_BATCH = 500;

    public function __construct(private readonly ContactDirectory $contacts) {}

    public function name(): string
    {
        return 'channels';
    }

    public function expand(DataSubject $subject): DataSubject
    {
        return $subject;
    }

    public function export(DataSubject $subject): array
    {
        $contactIds = $this->contactIds($subject);
        if ($contactIds === []) {
            return [];
        }
        $people = Identity::query()->whereIn('contact_id', $contactIds)->orderBy('created_at')->get();

        return array_values($people->map(fn (Identity $i): array => [
            'channel' => $i->channel->value,
            'name' => $i->name,
            'username' => $i->username,
            'linked' => true,
            'messages' => ChannelMessage::query()->where('identity_id', $i->id)->orderBy('created_at')->orderBy('id')->limit(self::MAX_MESSAGES)->get()
                ->map(fn (ChannelMessage $m): array => ['direction' => $m->direction, 'type' => $m->type, 'text' => $m->body['text'] ?? null, 'at' => $m->created_at->toIso8601String()])->values()->all(),
        ])->all());
    }

    public function redact(DataSubject $subject): int
    {
        if (! $subject->erase) {
            return 0;
        }
        $contactIds = $this->contactIds($subject);
        if ($contactIds === []) {
            return 0;
        }
        $deleted = 0;
        foreach (array_chunk($contactIds, self::ERASE_BATCH) as $batch) {
            // the Facebook comment ids that led to these people (channels_commenter_links) go with them: one statement
            // per batch, not one per person
            $in = implode(', ', array_fill(0, count($batch), '?::uuid'));
            DB::delete(<<<SQL
                delete from channels_commenter_links l
                using channels_identities i
                where i.workspace_id = l.workspace_id and i.contact_id in ({$in})
                  and l.account_id = i.account_id and l.recipient_id = i.external_id
                SQL, $batch);
            $deleted += Identity::query()->whereIn('contact_id', $batch)->delete();
        }
        $forgotten = Identity::query()->whereIn('suggested_contact_id', $contactIds)->update(['suggested_contact_id' => null]);
        DB::table('channels_handoffs')->whereIn('contact_id', $contactIds)->update(['contact_id' => null]);

        return (int) $deleted + $forgotten;
    }

    /** @return list<string> */
    private function contactIds(DataSubject $subject): array
    {
        return $subject->phones === [] ? [] : array_values($this->contacts->idsForPhones($subject->phones));
    }
}
