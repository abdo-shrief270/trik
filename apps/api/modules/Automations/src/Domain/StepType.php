<?php

declare(strict_types=1);

namespace Modules\Automations\Domain;

/** What a step does (#248). */
enum StepType: string
{
    case SendText = 'send_text';         // free-form text, inside the 24-hour window only
    case SendTemplate = 'send_template'; // an approved template, inside or outside the window
    case Wait = 'wait';
    case Branch = 'branch';
    case Tag = 'tag';                    // add or remove a conversation tag
    case Assign = 'assign';              // to a person or a team
    case Handoff = 'handoff';            // to a person or a team, with a note of what was collected; the run ends (#250)
    case SetField = 'set_field';         // a custom attribute of the contact
    case CreateNote = 'create_note';     // an internal note on the conversation (the team's task list)
    case Webhook = 'webhook';            // POST to the seller's https endpoint (SafeUrl)
    case Stop = 'stop';

    public function sends(): bool
    {
        return $this === self::SendText || $this === self::SendTemplate;
    }

    /**
     * What the person who publishes needs to hold for each step, on top of managing automations (the grant ceiling: an
     * automation never changes conversations or contacts in a way its publisher couldn't by hand). Sending is what
     * managing automations is for, like sending a campaign: no extra permission.
     */
    public function permission(): ?string
    {
        return match ($this) {
            self::Tag, self::CreateNote => 'inbox.conversations.reply',
            self::Assign, self::Handoff => 'inbox.conversations.assign',
            self::SetField => 'contacts.contacts.update',
            default => null,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t): string => $t->value, self::cases());
    }
}
