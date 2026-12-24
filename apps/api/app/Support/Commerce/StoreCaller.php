<?php

declare(strict_types=1);

namespace App\Support\Commerce;

/**
 * Who is calling the store pages API (`/v1/store-pages/*`): a connected store, never a Trik user. A StoreCallerResolver
 * makes one from a credential it has fully verified; everything after it trusts these ids.
 */
final readonly class StoreCaller
{
    /** Read Trik's page, the settings and the orders of the store. */
    public const string READ = 'pages:read';

    /** Change the settings, send a confirmation again, send a test message. */
    public const string WRITE = 'pages:write';

    /** A shopper on the store's thank-you page: the confirm link of their order and nothing else. */
    public const string SHOPPER = 'shopper:link';

    /** To end the connection: any credential may, whatever its scopes and whatever is switched off (AuthenticateStore). */
    public const string LEAVE = 'connection:end';

    /**
     * @param  string  $channel  where the call comes from, for the audit log: `woocommerce`, `shopify`, `store_api`
     * @param  array{type: string, id: string, label: string|null}  $actor  who inside the store, as far as the credential
     *                                                                      says: a store key, or the platform's own user id. Never a Trik user id
     * @param  list<string>  $scopes  READ, WRITE, SHOPPER
     * @param  string|null  $onlyOrder  the store's own id of the one order this credential speaks for, when it names one
     */
    public function __construct(
        public string $workspaceId,
        public string $storeId,
        public string $channel,
        public array $actor,
        public array $scopes,
        public ?string $onlyOrder = null,
    ) {}

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
