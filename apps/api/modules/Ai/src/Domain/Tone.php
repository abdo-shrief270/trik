<?php

declare(strict_types=1);

namespace Modules\Ai\Domain;

/** The voice the seller chose (#263), for the agent's replies and the assistant's rewrites. */
enum Tone: string
{
    case Friendly = 'friendly';
    case Formal = 'formal';
    case Playful = 'playful';
    case Concise = 'concise';

    public function instruction(): string
    {
        return match ($this) {
            self::Friendly => 'Warm and friendly, like a helpful shop assistant. Short sentences.',
            self::Formal => 'Polite and formal. No slang, no emoji.',
            self::Playful => 'Light and cheerful; one emoji at most.',
            self::Concise => 'As short as possible while still complete. No small talk.',
        };
    }
}
