<?php

declare(strict_types=1);

namespace App\Support\Mail;

use Illuminate\Notifications\AnonymousNotifiable;

/**
 * A notice to one person: their name for the greeting, and their language (`$locale`, Laravel's own). Plain properties
 * with defaults, so a notice queued by the previous release still reads.
 */
trait ToPerson
{
    public string $recipientName = '';

    public function to(string $name, string $locale): static
    {
        $this->recipientName = $name;
        $this->locale = $locale;

        return $this;
    }

    /** The address it is going to, for "sent to …" lines. */
    private function address(object $notifiable): string
    {
        $email = $notifiable instanceof AnonymousNotifiable ? ($notifiable->routes['mail'] ?? '') : ($notifiable->email ?? '');

        return is_string($email) ? $email : '';
    }
}
