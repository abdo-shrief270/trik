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
        // the Facebook comment ids that led to these people (channels_commenter_links) go with them
        foreach (DB::table('channels_identities')->whereIn('contact_id', $contactIds)->get(['account_id', 'external_id']) as $person) {
            DB::table('channels_commenter_links')->where('account_id', $person->account_id)->where('recipient_id', $person->external_id)->delete();
        }
        $deleted = Identity::query()->whereIn('contact_id', $contactIds)->delete();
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
