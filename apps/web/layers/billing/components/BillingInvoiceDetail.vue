<script setup lang="ts">
import { INVOICE_LINE_TYPES, invoiceTone, money, payable, taxPercent, type Invoice } from '../utils/billing'

/**
 * One invoice (#371): its lines, the totals (discount, VAT, credit used, what is left to pay), and the two things to
 * do with it: open the printable page, and pay it at a checkout. Used by the workspace's list and the organisation's.
 */
const props = defineProps<{ invoice: Invoice; printTo: string; canPay?: boolean; workspaceName?: string | null; /** In the end panel: one column, and its buttons are the panel's. */ panel?: boolean }>()
const { t, te, locale } = useI18n()
const { pay, paying } = usePayInvoice()

const egp = (v: number) => money(v, locale.value, props.invoice.currency)
const date = (iso?: string | null) => formatDate(iso, locale.value, 'long')
const lineName = (type: string, fallback: string) => ((INVOICE_LINE_TYPES as readonly string[]).includes(type) && te(`billing.invoice.line.${type}`) ? t(`billing.invoice.line.${type}`, { plan: props.invoice.plan, interval: t(`billing.interval.${props.invoice.interval}`) }) : fallback)
</script>

<template>
  <div class="text-body">
    <div class="flex flex-wrap items-center gap-2">
      <UiChip :tone="CHIP[invoiceTone(invoice.status)] ?? 'mute'">{{ t(`billing.invoice.status.${invoice.status}`) }}</UiChip>
      <span class="text-muted">{{ t(`billing.invoice.kind.${invoice.kind}`) }}</span>
      <span v-if="workspaceName" class="text-muted">· <bdi>{{ workspaceName }}</bdi></span>
    </div>
    <dl class="mt-4 grid gap-x-6 gap-y-3" :class="panel ? 'grid-cols-2' : 'md:grid-cols-2'">
      <div><dt class="text-caption text-muted">{{ t('billing.invoice.issued') }}</dt><dd>{{ date(invoice.issued_at) }}</dd></div>
      <div v-if="invoice.paid_at"><dt class="text-caption text-muted">{{ t('billing.invoice.paidOn') }}</dt><dd>{{ date(invoice.paid_at) }}</dd></div>
      <div v-else-if="invoice.voided_at"><dt class="text-caption text-muted">{{ t('billing.invoice.voidedOn') }}</dt><dd>{{ date(invoice.voided_at) }}</dd></div>
      <div v-else><dt class="text-caption text-muted">{{ t('billing.invoice.due') }}</dt><dd>{{ date(invoice.due_at) }}</dd></div>
      <div class="col-span-full"><dt class="text-caption text-muted">{{ t('billing.invoice.period') }}</dt><dd><bdi>{{ formatDate(invoice.period.start, locale, 'long') }} – {{ formatDate(invoice.period.end, locale, 'long') }}</bdi></dd></div>
    </dl>

    <table class="mt-5 w-full text-caption">
      <caption class="sr-only">{{ t('billing.invoice.lines') }}</caption>
      <thead class="text-caption text-muted">
        <tr class="border-b border-line">
          <th scope="col" class="py-2 text-start font-medium">{{ t('billing.invoice.item') }}</th>
          <th scope="col" class="px-2 py-2 text-end font-medium">{{ t('billing.invoice.qty') }}</th>
          <th scope="col" class="py-2 text-end font-medium">{{ t('billing.invoice.amount') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="(l, i) in invoice.lines" :key="i" class="border-b border-line align-top">
          <td class="py-2">{{ lineName(l.type, l.description) }}<span v-if="l.quantity > 1" class="block text-caption text-muted"><bdi>{{ egp(l.unit_amount) }}</bdi> {{ t('billing.invoice.each') }}</span></td>
          <td class="px-2 py-2 text-end tabular-nums"><bdi>{{ formatNumber(l.quantity, locale) }}</bdi></td>
          <td class="py-2 text-end tabular-nums whitespace-nowrap"><bdi>{{ egp(l.amount) }}</bdi></td>
        </tr>
      </tbody>
    </table>
    <dl class="ms-auto mt-3 grid max-w-xs grid-cols-[1fr_auto] gap-x-6 gap-y-1.5 text-caption">
      <dt class="text-muted">{{ t('billing.invoice.subtotal') }}</dt><dd class="text-end tabular-nums"><bdi>{{ egp(invoice.subtotal) }}</bdi></dd>
      <template v-if="invoice.discount > 0"><dt class="text-muted">{{ t('billing.invoice.discount') }}</dt><dd class="text-end tabular-nums"><bdi>{{ egp(-invoice.discount) }}</bdi></dd></template>
      <template v-if="invoice.tax_rate_basis_points > 0"><dt class="text-muted">{{ t('billing.invoice.tax', { rate: taxPercent(invoice.tax_rate_basis_points) }) }}</dt><dd class="text-end tabular-nums"><bdi>{{ egp(invoice.tax) }}</bdi></dd></template>
      <dt class="font-semibold">{{ t('billing.invoice.total') }}</dt><dd class="text-end font-semibold tabular-nums"><bdi>{{ egp(invoice.total) }}</bdi></dd>
      <template v-if="invoice.credit_applied > 0"><dt class="text-muted">{{ t('billing.invoice.credit') }}</dt><dd class="text-end tabular-nums"><bdi>{{ egp(-invoice.credit_applied) }}</bdi></dd></template>
      <dt class="font-semibold">{{ t('billing.invoice.amountDue') }}</dt><dd class="text-end font-display text-title font-bold tabular-nums"><bdi>{{ egp(invoice.amount_due) }}</bdi></dd>
    </dl>

    <div v-if="invoice.billing_contact" class="mt-5 rounded-control bg-surface-sunken p-3 text-caption">
      <p class="text-caption text-muted">{{ t('billing.invoice.billedTo') }}</p>
      <p><bdi>{{ invoice.billing_contact.company_name || invoice.billing_contact.email }}</bdi></p>
      <p v-if="invoice.billing_contact.tax_id" class="text-muted">{{ t('billing.contact.taxId') }}: <bdi dir="ltr">{{ invoice.billing_contact.tax_id }}</bdi></p>
      <p v-if="invoice.billing_contact.address" class="text-muted"><bdi>{{ invoice.billing_contact.address }}</bdi></p>
    </div>

    <div v-if="!panel" class="mt-5 flex flex-wrap gap-2">
      <UiButton v-if="canPay && payable(invoice)" :loading="paying === invoice.id" @click="pay(invoice.id)">{{ t('billing.invoice.pay') }}</UiButton>
      <UiButton variant="secondary" :to="printTo" target="_blank" rel="noopener">{{ t('billing.invoice.print') }}<UiIcon name="externalLink" :size="16" /></UiButton>
    </div>
  </div>
</template>
