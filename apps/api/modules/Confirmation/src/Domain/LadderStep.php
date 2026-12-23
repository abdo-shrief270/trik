<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/** The step an order is on, as the board draws it: WhatsApp → reminder → call → SMS, or what interrupted it. */
enum LadderStep: string
{
    case Waiting = 'waiting';     // the first message goes out within seconds
    case WhatsApp = 'whatsapp';   // asked, no answer yet
    case Reminder = 'reminder';   // reminded at least once
    case Call = 'call';           // a person calls
    case Sms = 'sms';             // the SMS went out (the number isn't on WhatsApp)
    case Address = 'address';     // waiting for the customer's address
    case Change = 'change';       // waiting for what to change
    case Deposit = 'deposit';     // waiting for the deposit
    case Done = 'done';           // answered, or settled by the team
    case Stopped = 'stopped';     // could not be sent, or not asked

    public static function of(?RunStatus $run, string $outcome, bool $callOpen, bool $smsSent, int $reminders): self
    {
        return match (true) {
            $callOpen => self::Call,
            $run === RunStatus::Pending => self::Waiting,
            $run === RunStatus::Sent => $reminders > 0 ? self::Reminder : self::WhatsApp,
            $run === RunStatus::AwaitingAddress => self::Address,
            $run === RunStatus::AwaitingChange => self::Change,
            $run === RunStatus::Escalated => $smsSent ? self::Sms : self::Call,
            $run === RunStatus::Resolved => $outcome === 'deposit_requested' ? self::Deposit : self::Done,
            default => self::Stopped,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
