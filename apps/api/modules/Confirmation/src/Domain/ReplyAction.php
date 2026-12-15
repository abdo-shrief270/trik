<?php

declare(strict_types=1);

namespace Modules\Confirmation\Domain;

/**
 * The buttons on the confirmation template. Their payload is "trik:c1:<action>:<run id>", set by Trik
 * when it sends the template, so a reply maps back to exactly one order. After Change, a session message offers what
 * to change (#111): the address, the items, or something else, with the same kind of payload.
 */
enum ReplyAction: string
{
    case Confirm = 'confirm';
    case Change = 'change';
    case Cancel = 'cancel';
    case ChangeAddress = 'change_address';
    case ChangeItems = 'change_items';
    case ChangeOther = 'change_other';
    case UpsellAdd = 'upsell_add';   // the add-on offered after Confirm (#188)
    case UpsellNo = 'upsell_no';

    public const PREFIX = 'trik:c1:';

    public function payload(string $runId): string
    {
        return self::PREFIX.$this->value.':'.$runId;
    }

    /** @return array{0: self, 1: string}|null the action and run id, or null if this is not ours */
    public static function parse(?string $payload): ?array
    {
        if ($payload === null || preg_match('/^trik:c1:(confirm|change|cancel|change_address|change_items|change_other|upsell_add|upsell_no):([0-9a-f-]{36})$/', $payload, $m) !== 1) {
            return null;
        }

        return [self::from($m[1]), $m[2]];
    }

    /** A button of the upsell offer (#188). */
    public function isUpsell(): bool
    {
        return $this === self::UpsellAdd || $this === self::UpsellNo;
    }

    /** One of the options offered after Change. */
    public function isChangeOption(): bool
    {
        return in_array($this, [self::ChangeAddress, self::ChangeItems, self::ChangeOther], true);
    }
}
