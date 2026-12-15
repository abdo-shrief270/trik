<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Infrastructure\Onboarding;

use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Contracts\OnboardingProvider;
use Modules\WhatsApp\Domain\Onboarding\OnboardedNumber;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailure;
use Modules\WhatsApp\Domain\Onboarding\OnboardingLaunch;
use Modules\WhatsApp\Domain\Provider;

/**
 * Development and tests (never in production: the Fake provider isn't offered there). Completes at once; `outcome`
 * plays every failure the real providers have, so the app's error states can be tried end to end.
 */
final class FakeOnboarding implements OnboardingProvider
{
    public const array OUTCOMES = ['success', 'cancelled', 'rejected', 'number_registered', 'token_invalid'];

    public function provider(): Provider
    {
        return Provider::Fake;
    }

    public function configured(): bool
    {
        return true;
    }

    public function start(string $state, string $returnUrl): OnboardingLaunch
    {
        return new OnboardingLaunch('instant', null, ['outcomes' => self::OUTCOMES]);
    }

    public function rules(): array
    {
        return [
            'outcome' => ['sometimes', 'string', 'in:'.implode(',', self::OUTCOMES)],
            'phone' => ['sometimes', 'string', 'regex:/^\+?\d{8,15}$/'],
        ];
    }

    public function claimedExternalId(array $input): ?string
    {
        return isset($input['phone']) ? 'fake-'.ltrim((string) $input['phone'], '+') : null;
    }

    public function complete(array $input): OnboardedNumber
    {
        $failure = match ($input['outcome'] ?? 'success') {
            'cancelled' => OnboardingFailure::Cancelled,
            'rejected' => OnboardingFailure::Rejected,
            'number_registered' => OnboardingFailure::NumberRegisteredElsewhere,
            'token_invalid' => OnboardingFailure::TokenInvalid,
            default => null,
        };
        if ($failure !== null) {
            throw new OnboardingFailed($failure);
        }
        $phone = isset($input['phone']) ? ltrim((string) $input['phone'], '+') : '2010'.random_int(10_000_000, 99_999_999);

        return new OnboardedNumber('fake-'.$phone, 'fake-waba-'.Str::lower(Str::random(8)), '+'.$phone, ['api_key' => 'fake-'.Str::random(24)]);
    }
}
