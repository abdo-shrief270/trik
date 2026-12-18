<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

/**
 * A payment gateway on the SELLER's own account (#205; ADR 0005: Trik never receives or holds the money): payment
 * links (#215), prepaid offers (#189) and deposits (#191) all go through it. The link's id travels to the gateway as
 * the merchant reference and comes back in the webhook, which is checked with the account's own secret.
 *
 * Implementations are stateless (Octane): the account comes with every call.
 */
interface PaymentGateway
{
    /** `fake`, `paymob`… */
    public function key(): string;

    public function name(): string;

    /** @return list<GatewayCapability> */
    public function capabilities(): array;

    /**
     * Validation rules of the account's credentials (the keys the seller pastes from the gateway's dashboard).
     *
     * @return array<string, list<string>>
     */
    public function credentialRules(): array;

    /** Checks the credentials with the gateway. @throws GatewayRequestFailed */
    public function verifyAccount(GatewayAccount $account): void;

    /** A hosted payment page for one link. @throws GatewayRequestFailed */
    public function createLink(GatewayAccount $account, LinkRequest $request): CreatedLink;

    /**
     * Verifies the webhook with the account's secret and reads it.
     *
     * @param  array<string, list<string|null>|string|null>  $headers  lower-cased names
     * @param  array<string, mixed>  $query
     *
     * @throws InvalidGatewayWebhook a bad signature (`unauthorized`) or an unreadable body
     */
    public function parseWebhook(GatewayAccount $account, string $body, array $headers, array $query): GatewayEvent;

    /**
     * Refunds a paid transaction (all or part). Returns the gateway's reference for the refund.
     *
     * @throws UnsupportedByGateway|GatewayRequestFailed
     */
    public function refund(GatewayAccount $account, string $transactionId, int $amount, string $currency): string;
}
