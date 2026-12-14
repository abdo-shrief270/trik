<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\Domain\Money;

/**
 * A printable invoice (HTML, ready for the browser's "Save as PDF"), Arabic and English. Every value is escaped; the
 * page loads nothing (no scripts, fonts or images) and is served with a CSP that forbids it.
 */
final class InvoiceHtml
{
    /** @param array<string, mixed> $invoice Invoices::present() */
    public function render(array $invoice, string $workspaceName): string
    {
        $e = fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $cur = (string) $invoice['currency'];
        $money = fn (mixed $v): string => $e(Money::format((int) $v, $cur));
        $issuer = (array) config('billing.issuer', []);
        /** @var array<string, string|null>|null $contact */
        $contact = $invoice['billing_contact'];
        $rows = '';
        foreach ((array) $invoice['lines'] as $line) {
            $line = (array) $line;
            $rows .= '<tr><td>'.$e($line['description'] ?? '').'</td><td class="n">'.$e($line['quantity'] ?? 1).'</td><td class="n">'
                .$money($line['unit_amount'] ?? 0).'</td><td class="n">'.$money($line['amount'] ?? 0).'</td></tr>';
        }
        $billTo = $e($contact['company_name'] ?? $workspaceName)
            .($contact !== null ? '<br>'.$e($contact['email'] ?? '').(($contact['tax_id'] ?? null) !== null ? '<br>Tax ID / الرقم الضريبي: '.$e($contact['tax_id']) : '')
                .(($contact['address'] ?? null) !== null ? '<br>'.$e($contact['address']) : '') : '');
        $status = ['open' => 'Due · مستحقة', 'paid' => 'Paid · مدفوعة', 'void' => 'Void · ملغاة', 'uncollectible' => 'Uncollectible · غير قابلة للتحصيل'][(string) $invoice['status']] ?? '';
        $tax = (int) $invoice['tax_rate_basis_points'] > 0
            ? '<tr><td colspan="3">VAT / ضريبة القيمة المضافة ('.$e(intdiv((int) $invoice['tax_rate_basis_points'], 100)).'%)</td><td class="n">'.$money($invoice['tax']).'</td></tr>' : '';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Invoice '.$e($invoice['number']).'</title>'
            .'<style>body{font-family:system-ui,sans-serif;margin:40px;color:#111}h1{margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:24px}'
            .'td,th{border-bottom:1px solid #ddd;padding:8px;text-align:start}.n{text-align:end;font-variant-numeric:tabular-nums}.muted{color:#666}'
            .'.cols{display:flex;justify-content:space-between;gap:24px;margin-top:24px}@media print{body{margin:0}}</style></head><body>'
            .'<h1>Invoice · فاتورة '.$e($invoice['number']).'</h1><div class="muted">'.$e($status).'</div>'
            .'<div class="cols"><div><strong>'.$e($issuer['name'] ?? 'Trik').'</strong>'
            .(($issuer['address'] ?? '') !== '' ? '<br>'.$e($issuer['address']) : '').(($issuer['tax_id'] ?? '') !== '' ? '<br>Tax ID / الرقم الضريبي: '.$e($issuer['tax_id']) : '').'</div>'
            .'<div><strong>Bill to · إلى</strong><br>'.$billTo.'</div>'
            .'<div>Issued · التاريخ: '.$e(substr((string) $invoice['issued_at'], 0, 10)).'<br>Due · الاستحقاق: '.$e(substr((string) $invoice['due_at'], 0, 10))
            .'<br>Period · الفترة: '.$e(substr((string) ($invoice['period']['start'] ?? ''), 0, 10)).' → '.$e(substr((string) ($invoice['period']['end'] ?? ''), 0, 10)).'</div></div>'
            .'<table><thead><tr><th>Description · البيان</th><th class="n">Qty · الكمية</th><th class="n">Unit · السعر</th><th class="n">Amount · المبلغ</th></tr></thead><tbody>'.$rows.'</tbody>'
            .'<tfoot><tr><td colspan="3">Subtotal / الإجمالي قبل الخصم</td><td class="n">'.$money($invoice['subtotal']).'</td></tr>'
            .((int) $invoice['discount'] > 0 ? '<tr><td colspan="3">Discount / خصم</td><td class="n">-'.$money($invoice['discount']).'</td></tr>' : '')
            .$tax.'<tr><td colspan="3"><strong>Total / الإجمالي</strong></td><td class="n"><strong>'.$money($invoice['total']).'</strong></td></tr>'
            .((int) $invoice['credit_applied'] > 0 ? '<tr><td colspan="3">Credit / رصيد</td><td class="n">-'.$money($invoice['credit_applied']).'</td></tr>' : '')
            .'<tr><td colspan="3"><strong>Amount due / المطلوب</strong></td><td class="n"><strong>'.$money($invoice['amount_due']).'</strong></td></tr></tfoot></table>'
            .'</body></html>';
    }
}
