<?php

declare(strict_types=1);

use Modules\Billing\Application\InvoiceHtml;

/** The printed invoice (A13): whatever a seller, a plan or Trik's own settings hold, it is text on white paper. */
it('escapes every value and stays a light page with nothing to load', function (): void {
    $bad = '"><script>alert(1)</script><img src=x onerror=alert(1)>';
    config(['billing.issuer' => ['name' => "Trik {$bad}", 'address' => "Cairo {$bad}", 'tax_id' => "1 {$bad}"]]);
    $html = app(InvoiceHtml::class)->render([
        'number' => "TRK-1 {$bad}", 'status' => 'paid', 'currency' => 'EGP', 'issued_at' => $bad, 'due_at' => $bad, 'paid_at' => $bad,
        'period' => ['start' => $bad, 'end' => $bad], 'tax_rate_basis_points' => 1400, 'subtotal' => 100_000, 'discount' => 10_000, 'tax' => 12_600,
        'total' => 102_600, 'credit_applied' => 2_600, 'amount_due' => 100_000,
        'billing_contact' => ['company_name' => "شركة {$bad}", 'email' => $bad, 'address' => $bad, 'tax_id' => $bad],
        'lines' => [['description' => $bad, 'quantity' => $bad, 'unit_amount' => 100_000, 'amount' => 100_000]],
    ], "Shop {$bad}");

    expect($html)->not->toContain('<script')->not->toContain('<img')->not->toContain(' onerror=alert(1)>')->not->toContain('prefers-color-scheme')
        ->toContain('شركة &quot;&gt;&lt;script&gt;')->toContain('color-scheme:light')
        ->toContain('Paid on')->toContain('(14%)')->toContain('Paid from credit');
});

it('names the workspace when there is no billing contact, and the due date while it is not paid', function (): void {
    $html = app(InvoiceHtml::class)->render([
        'number' => 'TRK-2', 'status' => 'open', 'currency' => 'EGP', 'issued_at' => '2026-12-01T00:00:00Z', 'due_at' => '2026-12-08T00:00:00Z', 'paid_at' => null,
        'period' => null, 'tax_rate_basis_points' => 0, 'subtotal' => 100, 'discount' => 0, 'tax' => 0, 'total' => 100, 'credit_applied' => 0, 'amount_due' => 100,
        'billing_contact' => null, 'lines' => [],
    ], 'بيت <القطن>');

    expect($html)->toContain('<strong dir="auto">بيت &lt;القطن&gt;</strong>')->toContain('2026-12-08')
        ->not->toContain('Paid on')->not->toContain('VAT')->not->toContain('Discount')->not->toContain('Tax ID');
});
