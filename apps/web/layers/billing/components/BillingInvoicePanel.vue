<script setup lang="ts">
import { payable, type Invoice } from '../utils/billing'

/** S7: one invoice in the end panel: from the list when it is there, otherwise fetched (an email's link, an older one). */
const props = defineProps<{ id: string; listed?: Invoice; canPay: boolean }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { pay, paying } = usePayInvoice()
const fetched = ref<Invoice | null>(null)
const failed = ref(false)
const invoice = computed(() => props.listed ?? (fetched.value?.id === props.id ? fetched.value : null))
async function read(id: string) {
  failed.value = false
  if (props.listed) return
  try {
    const res = await call(useApi().GET('/billing/invoices/{invoice}', { params: { ...inWorkspace(), path: { invoice: id } } }))
    if (props.id === id) fetched.value = res.data
  } catch {
    if (props.id === id) failed.value = true
  }
}
watch(() => props.id, read, { immediate: true })
useLive('billing', () => read(props.id))
</script>

<template>
  <UiEndPanel :title="invoice ? invoice.number : t('billing.invoices.one')" :subtitle="invoice ? t(`billing.invoice.kind.${invoice.kind}`) : undefined" @close="emit('close')">
    <SettingsCard v-if="invoice" padded><BillingInvoiceDetail :invoice="invoice" panel print-to="" /></SettingsCard>
    <UiErrorState v-else-if="failed" compact no-retry :message="t('billing.invoice.notFound')" />
    <div v-else aria-busy="true"><UiSkeleton class="h-5 w-40" /><UiSkeleton class="mt-4 h-40 w-full" /></div>
    <template v-if="invoice" #footer>
      <UiButton v-if="canPay && payable(invoice)" :loading="paying === invoice.id" @click="pay(invoice.id)">{{ t('billing.invoice.pay') }}</UiButton>
      <UiButton variant="secondary" :to="`/settings/billing/invoice-print?invoice=${invoice.id}`" target="_blank" rel="noopener">{{ t('billing.invoice.print') }}<UiIcon name="externalLink" :size="16" /></UiButton>
    </template>
  </UiEndPanel>
</template>
