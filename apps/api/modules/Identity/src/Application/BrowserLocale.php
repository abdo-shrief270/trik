<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use Illuminate\Http\Request;
use Modules\Identity\Infrastructure\Models\User;

/**
 * People whose language was never set (#89: everyone from before languages, `locale_set_at` null) get their browser's
 * language once, on their next sign-in or session load (GET /auth/me): the first of ar/en in Accept-Language, else
 * Arabic. From then on it is set, and only the person changes it (PATCH /auth/me). A request without Accept-Language
 * (an API token client) changes nothing. Race-safe: the write only applies while the language is still unset, so a
 * choice made in the meantime always wins.
 */
final class BrowserLocale
{
    public function adopt(User $user, Request $request): void
    {
        $header = trim((string) $request->headers->get('Accept-Language', ''));
        if ($user->locale_set_at !== null || $header === '') {
            return;
        }

        $locale = (string) $request->getPreferredLanguage(User::LOCALES);
        $now = now();
        $written = User::query()->whereKey($user->id)->whereNull('locale_set_at')->toBase()
            ->update(['locale' => $locale, 'locale_set_at' => $now]);

        if ($written === 1) {
            $user->forceFill(['locale' => $locale, 'locale_set_at' => $now])->syncOriginal();
        } else {
            $user->refresh(); // set meanwhile (another tab, another device): keep theirs
        }
    }
}
