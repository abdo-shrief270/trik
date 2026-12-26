<?php

declare(strict_types=1);

namespace Modules\WhatsApp\Application;

use App\Support\Cache\Durable;
use App\Support\Encryption\UnreadableSecret;
use App\Support\Http\Problem;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\WhatsApp\Application\Contracts\OnboardingProvider;
use Modules\WhatsApp\Application\Exceptions\ProviderRequestFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardingFailed;
use Modules\WhatsApp\Domain\Onboarding\OnboardingLaunch;
use Modules\WhatsApp\Domain\Provider;
use Modules\WhatsApp\Infrastructure\Models\Onboarding;
use Modules\WhatsApp\Infrastructure\Models\WhatsAppNumber;
use Modules\WhatsApp\Infrastructure\WebhookRouter;
use Modules\Workspaces\Application\AuditLog;

/**
 * "Connect WhatsApp" inside the app (#48, #330), provider-agnostic (OnboardingProvider: 360dialog, Meta Embedded Signup,
 * Fake), in the active workspace:
 *
 *  - start(): checks the workspace has room for a number, keeps an onboarding with the hash of a fresh state token
 *    (expires after `whatsapp.onboarding.expires_minutes`), and returns what the browser opens or runs;
 *  - complete(): the browser comes back with the state and the provider's fields. The state must match (CSRF: a code
 *    or channel from someone else's browser can't be completed here), the onboarding must be pending and not expired.
 *    The adapter turns the fields into ids and credentials; ConnectNumber stores them (credentials encrypted), checks
 *    the number limit, reads the number's health and points the webhook at Trik. Completing a completed onboarding
 *    returns its number (idempotent); a failed one stays failed with its code. The provider is asked outside any
 *    transaction (two short ones check the signup before and record the outcome after), under a lock per signup: a
 *    second completion meanwhile is 409 `onboarding-in-progress`.
 *  - The webhook is "verified" by the first delivery for the number (WebhookBatchProcessor sets webhook_verified_at);
 *    the Fake provider simulates one at once, and POST /whatsapp/numbers/{number}/test-message sends a real one.
 *
 * Audited: `whatsapp.number_connected`, `whatsapp.onboarding_failed`.
 */
final class OnboardNumber
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ConnectNumber $connect,
        private readonly NumberLimits $limits,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
        private readonly AcceptWebhook $webhooks,
        private readonly WebhookRouter $router,
        private readonly MetaApps $apps,
    ) {}

    /** The provider "Connect WhatsApp" uses by default here (config, else 360dialog in production and Fake elsewhere). */
    public function defaultProvider(): Provider
    {
        $configured = (string) config('whatsapp.onboarding.provider', '');

        return Provider::tryFrom($configured) ?? (app()->isProduction() ? Provider::Dialog360 : Provider::Fake);
    }

    /** Whether a seller can connect a number in the app through a real provider: its credentials are on the server. */
    public function ready(): bool
    {
        $provider = $this->defaultProvider();

        return $provider !== Provider::Fake && $this->providers->onboarding($provider)?->configured() === true;
    }

    /** @return array{onboarding: Onboarding, launch: OnboardingLaunch, state: string} */
    public function start(?Provider $provider, string $userId): array
    {
        $provider ??= $this->defaultProvider();
        $adapter = $this->adapter($provider);
        $this->limits->check($this->tenant->require());

        $state = Str::random(48);
        $onboarding = Onboarding::query()->create([
            'provider' => $provider,
            'state_hash' => hash('sha256', $state),
            'status' => 'pending',
            'started_by' => $userId,
            'expires_at' => now()->addMinutes(max(5, (int) config('whatsapp.onboarding.expires_minutes', 60))),
        ]);
        $return = rtrim((string) config('app.frontend_url'), '/').'/settings/whatsapp?onboarding='.$onboarding->id;

        return ['onboarding' => $onboarding, 'launch' => $adapter->start($state, $return), 'state' => $state];
    }

    /**
     * The provider's fields for the completion request (validated by the caller).
     *
     * @return array<string, list<mixed>>
     */
    public function rules(Onboarding $onboarding): array
    {
        return $this->adapter($onboarding->provider)->rules();
    }

    public function find(string $id): Onboarding
    {
        return Str::isUuid($id) ? (Onboarding::query()->find($id) ?? throw Problem::notFound('onboarding-not-found', 'No such onboarding.'))
            : throw Problem::notFound('onboarding-not-found', 'No such onboarding.');
    }

    /**
     * Refuses a state that isn't this onboarding's, or a completion by someone other than who started it (403
     * `onboarding-state-invalid`): nothing changes.
     */
    public function checkState(Onboarding $onboarding, string $state, string $userId): void
    {
        $sameUser = $onboarding->started_by === null || hash_equals($onboarding->started_by, $userId);
        if (! hash_equals($onboarding->state_hash, hash('sha256', $state)) || ! $sameUser) {
            throw Problem::forbidden('onboarding-state-invalid', 'This signup was not started from here, or the link is wrong. Start again.');
        }
    }

    /**
     * @param  array<string, mixed>  $input  the provider's fields, validated
     * @param  string|null  $error  what the browser reported instead of a result (`cancelled`)
     * @return array{number: WhatsAppNumber, created: bool}
     */
    public function complete(Onboarding $onboarding, array $input, ?string $error, string $userId): array
    {
        $workspaceId = $this->tenant->require();

        // one completion at a time per signup: the provider is asked outside any transaction, so the row lock can't
        // serialise two requests any more (the second would spend the single-use code and fail the first)
        $locks = Durable::store()->getStore();
        if (! $locks instanceof LockProvider) {
            throw new \RuntimeException('Onboarding needs a cache store that supports locks (Redis in production).');
        }
        $lock = $locks->lock('whatsapp-onboarding:'.$onboarding->id, 120);
        if (! $lock->get()) {
            throw new Problem(409, 'onboarding-in-progress', 'Conflict', 'This signup is being completed by another request. Try again in a moment.', [], ['Retry-After' => '5']);
        }
        try {
            $result = $this->completeOnce($onboarding, $input, $error, $workspaceId);
        } finally {
            $lock->release();
        }

        if ($result['failure'] !== null) {
            if ($result['failed'] ?? false) {
                $this->audit->workspace($workspaceId, 'whatsapp.onboarding_failed', $userId, null, ['onboarding_id' => $onboarding->id, 'provider' => $onboarding->provider->value, 'code' => $result['failure']->problemCode]);
            }

            throw $result['failure'];
        }
        $number = $result['number'] ?? throw Problem::conflict('onboarding-closed', 'This signup is finished.');

        if ($result['created']) {
            $this->audit->workspace($workspaceId, 'whatsapp.number_connected', $userId, null, [
                'number_id' => $number->id, 'provider' => $number->provider->value, 'display_phone_number' => $number->display_phone_number, 'via' => 'onboarding',
            ]);
            if ($number->provider === Provider::Fake) {
                $this->simulateWebhook($number);
            }
        }

        return ['number' => $number->refresh(), 'created' => $result['created']];
    }

    /**
     * Checks the signup (a short transaction), asks the provider and connects the number (outside it: Meta's and
     * 360dialog's calls take seconds and must not hold a row lock or a connection), then records the outcome (another
     * short transaction). Called under the signup's lock.
     *
     * @param  array<string, mixed>  $input
     * @return array{number: WhatsAppNumber|null, created: bool, failure: Problem|null, failed?: bool}
     */
    private function completeOnce(Onboarding $onboarding, array $input, ?string $error, string $workspaceId): array
    {
        /** @var array{number: WhatsAppNumber|null, created: bool, failure: Problem|null, failed?: bool}|null $settled */
        $settled = DB::transaction(function () use ($onboarding, $input, $error, $workspaceId): ?array {
            /** @var Onboarding $locked */
            $locked = Onboarding::query()->whereKey($onboarding->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'completed') {
                $number = $locked->number_id !== null ? WhatsAppNumber::query()->find($locked->number_id) : null;
                if ($number === null) {
                    return ['number' => null, 'created' => false, 'failure' => Problem::conflict('onboarding-closed', 'This signup is finished and its number was removed. Start again.')];
                }

                return ['number' => $number, 'created' => false, 'failure' => null];
            }
            if ($locked->status === 'failed') {
                return ['number' => null, 'created' => false, 'failure' => Problem::make(409, 'onboarding-closed', 'This signup ended without a number. Start again.', ['failure_code' => $locked->failure_code])];
            }
            if ($locked->expires_at->isPast()) {
                return $this->fail($locked, Problem::make(410, 'onboarding-expired', 'This signup took too long and expired. Start again.'));
            }
            if ($error !== null) {
                return $this->fail($locked, Problem::make(409, 'onboarding-cancelled', 'The WhatsApp signup was cancelled before it finished.'));
            }

            // a number connected in another workspace (on any shard) is refused before the provider is asked anything
            $claimed = $this->adapter($locked->provider)->claimedExternalId($input);
            $route = $claimed !== null ? $this->router->byExternalId($locked->provider, $claimed) : null;
            if ($route !== null && $route['workspace_id'] !== $workspaceId) {
                return $this->fail($locked, Problem::conflict('number-connected-elsewhere', 'This number is connected to another Trik workspace. Disconnect it there first.'));
            }

            return null;
        });
        if ($settled !== null) {
            return $settled;
        }

        // the provider, outside any transaction
        [$number, $failure] = [null, null];
        try {
            $onboarded = $this->adapter($onboarding->provider)->complete($input);
            $number = $this->connect->handle($onboarding->provider, $onboarded->externalId, $onboarded->credentials, $onboarded->wabaId, $onboarded->displayPhoneNumber,
                // the same phone, until now on the seller's own Meta app: it stays the same number in Trik
                replaces: $this->apps->numberWithPhone($onboarded->displayPhoneNumber));
        } catch (OnboardingFailed $e) {
            $failure = Problem::make($e->failure->status(), $e->failure->value, $e->failure->detail(), ['provider_message' => Str::limit($e->getMessage(), 300)]);
        } catch (UniqueConstraintViolationException) {
            $failure = Problem::conflict('number-connected-elsewhere', 'This number is connected to another Trik workspace. Disconnect it there first.');
        } catch (Problem $p) {
            if ($p->problemCode === ConnectNumber::IN_PROGRESS) {
                // another request is connecting this number right now: that passes, so the signup stays pending
                return ['number' => null, 'created' => false, 'failure' => $p];
            }
            // the number limit (402 / 409), checked under the workspace's lock in ConnectNumber; connected elsewhere
            $failure = $p;
        } catch (ProviderRequestFailed|UnreadableSecret $e) {
            if ($e instanceof ProviderRequestFailed && $e->retryable) {
                // the onboarding stays pending: the browser can complete it again in a moment
                return ['number' => null, 'created' => false, 'failure' => new Problem(503, 'onboarding-provider-unavailable', 'Service Unavailable', 'WhatsApp\'s provider did not answer. Try again in a moment.', [], ['Retry-After' => '30'])];
            }
            $failure = Problem::make(422, 'onboarding-rejected', 'WhatsApp did not accept this business or number.', ['provider_message' => Str::limit($e->getMessage(), 300)]);
        }

        return DB::transaction(function () use ($onboarding, $failure, $number): array {
            /** @var Onboarding $locked */
            $locked = Onboarding::query()->whereKey($onboarding->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'completed') {
                // completed meanwhile (the signup's lock ran out under a very slow provider): a late failure never undoes it
                return ['number' => WhatsAppNumber::query()->find($locked->number_id), 'created' => false, 'failure' => null];
            }
            if ($failure !== null || $number === null) {
                return $this->fail($locked, $failure ?? Problem::conflict('onboarding-closed', 'This signup ended without a number. Start again.'));
            }
            $locked->forceFill(['status' => 'completed', 'number_id' => $number->id, 'completed_at' => now()])->save();

            return ['number' => $number, 'created' => true, 'failure' => null];
        });
    }

    /** The Fake provider's "test message": a delivery through the real intake, which marks the webhook verified. */
    public function simulateWebhook(WhatsAppNumber $number): void
    {
        $this->webhooks->handle($number->id, $number->provider, ['object' => 'whatsapp_business_account', 'entry' => [[
            'id' => (string) $number->waba_id,
            'changes' => [['field' => 'messages', 'value' => [
                'messaging_product' => 'whatsapp',
                'metadata' => ['display_phone_number' => (string) $number->display_phone_number, 'phone_number_id' => $number->external_id],
                'statuses' => [['id' => 'wamid.trik-webhook-check.'.Str::lower(Str::random(16)), 'status' => 'sent', 'timestamp' => (string) now()->getTimestamp(), 'recipient_id' => '0']],
            ]]],
        ]]]);
    }

    private function adapter(Provider $provider): OnboardingProvider
    {
        $adapter = $this->providers->onboarding($provider);
        if ($adapter === null) {
            throw Problem::unprocessable('onboarding-provider-unsupported', "Connecting through {$provider->value} isn't offered here.");
        }
        if (! $adapter->configured()) {
            throw new Problem(503, 'onboarding-unavailable', 'Service Unavailable', 'Connecting WhatsApp in the app is not set up yet. Contact Trik support.');
        }

        return $adapter;
    }

    /** @return array{number: null, created: false, failure: Problem, failed: true} */
    private function fail(Onboarding $onboarding, Problem $problem): array
    {
        $onboarding->forceFill(['status' => 'failed', 'failure_code' => $problem->problemCode, 'completed_at' => now()])->save();

        return ['number' => null, 'created' => false, 'failure' => $problem, 'failed' => true];
    }
}
