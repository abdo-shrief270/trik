<?php

declare(strict_types=1);

namespace App\Support\Developer;

use Illuminate\Http\Request;

/**
 * The caller of a public API request (#284, #286): a developer key, not a member. The Developer module's key
 * middleware sets it on the request; other modules' public controllers read the scopes from here. Request-scoped
 * (Octane-safe): nothing is kept between requests.
 */
final readonly class ApiCaller
{
    public const string ATTRIBUTE = 'trik.api_caller';

    /** Reveals customers' phone numbers and emails (otherwise masked, as for members without contacts.pii.view). */
    public const string PII_SCOPE = 'contacts.pii';

    /** @param list<string> $scopes */
    public function __construct(
        public string $workspaceId,
        public string $keyId,
        public string $keyPrefix,
        public array $scopes,
        /** a test key (`trk_test_…`): nothing is sent, nothing is charged */
        public bool $sandbox,
    ) {}

    public static function of(?Request $request = null): ?self
    {
        $request ??= app()->bound('request') ? app('request') : null;
        $caller = $request instanceof Request ? $request->attributes->get(self::ATTRIBUTE) : null;

        return $caller instanceof self ? $caller : null;
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    public function revealsPersonalData(): bool
    {
        return $this->can(self::PII_SCOPE);
    }

    /**
     * For audit entries made by a key: who did it, as the workspace audit log shows it.
     *
     * @return array{api_key: string}
     */
    public function audit(): array
    {
        return ['api_key' => $this->keyPrefix];
    }
}
