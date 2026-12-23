<?php

declare(strict_types=1);

namespace Modules\Billing\Application;

use Modules\Billing\Domain\Money;

/**
 * A printable invoice (HTML, ready for the browser's "Save as PDF"), Arabic and English. Every value is escaped; the
 * page loads nothing (no scripts, fonts or images) and is served with a CSP that forbids it. Black on white whatever the
 * reader's theme (A13): it is a paper.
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
        $day = fn (mixed $v): string => $e(substr((string) $v, 0, 10));
        $pair = fn (string $en, string $ar): string => $en.' <span class="ar" lang="ar" dir="rtl">'.$ar.'</span>';
        $line = fn (string $label, string $value, string $class = ''): string => '<tr'.($class !== '' ? ' class="'.$class.'"' : '').'><td>'.$label.'</td><td class="n">'.$value.'</td></tr>';
        $fact = fn (string $label, string $value): string => '<div><div class="muted">'.$label.'</div><strong>'.$value.'</strong></div>';
        $rows = '';
        foreach ((array) $invoice['lines'] as $row) {
            $row = (array) $row;
            $rows .= '<tr><td dir="auto">'.$e($row['description'] ?? '').'</td><td class="n">'.$e($row['quantity'] ?? 1).'</td><td class="n">'
                .$money($row['unit_amount'] ?? 0).'</td><td class="n">'.$money($row['amount'] ?? 0).'</td></tr>';
        }
        $taxId = $pair('Tax ID', 'الرقم الضريبي').' ';
        $from = array_filter([
            ($issuer['address'] ?? '') !== '' ? $e($issuer['address']) : null,
            ($issuer['tax_id'] ?? '') !== '' ? $taxId.$e($issuer['tax_id']) : null,
        ]);
        $billTo = array_filter([
            ($contact['email'] ?? '') !== '' ? $e($contact['email'] ?? '') : null,
            ($contact['address'] ?? '') !== '' ? $e($contact['address'] ?? '') : null,
            ($contact['tax_id'] ?? '') !== '' ? $taxId.$e($contact['tax_id'] ?? '') : null,
        ]);
        $statuses = ['open' => ['Due', 'مستحقة'], 'paid' => ['Paid', 'مدفوعة'], 'void' => ['Void', 'ملغاة'], 'uncollectible' => ['Uncollectible', 'غير قابلة للتحصيل']];
        $status = $statuses[(string) $invoice['status']] ?? null;
        $basisPoints = (int) $invoice['tax_rate_basis_points'];

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>Invoice '.$e($invoice['number']).'</title>'
            .'<style>:root{color-scheme:light}*{box-sizing:border-box}body{font:14px/1.5 Geist,Cairo,system-ui,sans-serif;margin:0;padding:56px;background:#fff;color:#14121F;font-variant-numeric:tabular-nums}'
            .'h1{font-size:22px;line-height:1.3;margin:0}h2{font-size:15px;margin:36px 0 10px}.muted,.ar{color:#5F6673}.ar{font-weight:400;font-size:.92em;unicode-bidi:isolate}'
            .'.top{display:flex;flex-wrap:wrap;justify-content:space-between;gap:16px}.end{text-align:end}.chip{display:inline-block;margin-top:8px;padding:0 8px;border:1px solid #878C97;border-radius:4px;font-size:12.5px;line-height:22px}'
            .'.facts{display:flex;flex-wrap:wrap;gap:16px 32px;margin-top:32px;padding:16px 0;border:solid #E5E7EB;border-width:1px 0}.facts>:first-child{flex:1 1 200px}'
            .'table{width:100%;border-collapse:collapse}th{font-size:12.5px;font-weight:500;color:#5F6673;background:#FAFAFB}td,th{border-bottom:1px solid #E5E7EB;padding:10px 12px;text-align:start;overflow-wrap:anywhere}'
            .'.n{text-align:end;white-space:nowrap;overflow-wrap:normal}.sum{width:min(100%,360px);margin:16px 0 0 auto;break-inside:avoid}.sum td{border:0;padding:5px 12px}.sum .total td{border-top:1px solid #14121F;padding-top:8px;font-size:16px;font-weight:700}tr{break-inside:avoid}'
            .'@media (max-width:560px){body{padding:20px 16px}td,th{padding:8px 6px}.end{text-align:start}}@media print{body{padding:0}th{background:none}@page{margin:18mm}}</style></head><body>'
            .'<div class="top"><div><strong>'.$e($issuer['name'] ?? 'Trik').'</strong>'.($from !== [] ? '<div class="muted">'.implode('<br>', $from).'</div>' : '').'</div>'
            .'<div class="end"><h1>'.$pair('Invoice', 'فاتورة').' '.$e($invoice['number']).'</h1>'.($status !== null ? '<span class="chip">'.$pair(...$status).'</span>' : '').'</div></div>'
            .'<div class="facts"><div><div class="muted">'.$pair('Billed to', 'الفاتورة على').'</div><strong dir="auto">'.$e($contact['company_name'] ?? $workspaceName).'</strong>'
            .($billTo !== [] ? '<div class="muted">'.implode('<br>', $billTo).'</div>' : '').'</div>'
            .$fact($pair('Issued', 'اتصدرت'), $day($invoice['issued_at']))
            .(($invoice['paid_at'] ?? null) !== null ? $fact($pair('Paid on', 'اتدفعت'), $day($invoice['paid_at'])) : $fact($pair('Due', 'الاستحقاق'), $day($invoice['due_at'])))
            .$fact($pair('Period', 'الفترة'), $day($invoice['period']['start'] ?? '').' – '.$day($invoice['period']['end'] ?? '')).'</div>'
            .'<h2>'.$pair('What this invoice is for', 'الفاتورة دي على إيه').'</h2>'
            .'<table><thead><tr><th>'.$pair('Item', 'البيان').'</th><th class="n">'.$pair('Qty', 'الكمية').'</th><th class="n">'.$pair('Each', 'السعر').'</th><th class="n">'.$pair('Amount', 'المبلغ').'</th></tr></thead><tbody>'.$rows.'</tbody></table>'
            .'<table class="sum"><tbody>'.$line($pair('Subtotal', 'الإجمالي قبل الخصم'), $money($invoice['subtotal']))
            .((int) $invoice['discount'] > 0 ? $line($pair('Discount', 'خصم'), '-'.$money($invoice['discount'])) : '')
            .($basisPoints > 0 ? $line($pair('VAT', 'ضريبة القيمة المضافة').' ('.$e(intdiv($basisPoints, 100)).'%)', $money($invoice['tax'])) : '')
            .$line($pair('Total', 'الإجمالي'), $money($invoice['total']), 'total')
            .((int) $invoice['credit_applied'] > 0 ? $line($pair('Paid from credit', 'اتدفع من الرصيد'), '-'.$money($invoice['credit_applied']), 'muted') : '')
            .$line('<strong>'.$pair('Amount due', 'المطلوب').'</strong>', '<strong>'.$money($invoice['amount_due']).'</strong>').'</tbody></table>'
            .'</body></html>';
    }
}
