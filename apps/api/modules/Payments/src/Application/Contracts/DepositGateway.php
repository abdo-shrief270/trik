<?php

declare(strict_types=1);

namespace Modules\Payments\Application\Contracts;

use Illuminate\Http\Request;

/**
 * A payment gateway on the SELLER's own account (#191; ADR 0005: Trik never receives or holds the money). Today only
 * the fake gateway exists (`FakeDepositGateway`, refused in production); Paymob and Fawry plug in here once the seller
 * connects their account: a hosted payment link per deposit, and a signed webhook that says it was paid.
 *
 * The deposit's id travels to the gateway as its merchant reference and comes back in the webhook, so the webhook finds
 * the deposit (and its workspace) without trusting anything else in the body.
 */
interface DepositGateway
{
    public function name(): string;

    /** False where the gateway may not run (the fake one in production, a real one without the seller's keys). */
    public function usable(): bool;

    /** A payment page for one deposit; `$token` is the secret part of Trik's own fake page (real gateways ignore it). */
    public function link(string $depositId, string $token, int $amount, string $currency, string $description): DepositLink;

    /** Verifies the webhook's signature and reads it. @throws \InvalidArgumentException a bad signature or body */
    public function webhook(Request $request): DepositEvent;
}
