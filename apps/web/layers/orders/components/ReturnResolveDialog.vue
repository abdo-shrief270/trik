<script setup lang="ts">
import type { components } from '~/types/api'
import { minorToText } from '../utils/ops'

/** Settle a received return (#197): the money that went back (recorded, never moved by Trik), an exchange, or neither. */
type Order = components['schemas']['Order']
type Return = components['schemas']['ReturnRequest']
type Method = 'cash' | 'wallet' | 'bank' | 'gateway' | 'store_credit'
const props = defineProps<{ item: Return; order: Order | null | undefined }>()
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ settled: [Return | null] }>()
const { t, locale } = useI18n()
const explain = useReturnError()
const { currency, currencyKnown } = useWorkspaceSettings()
/** The order's own currency, else the shop's once it is known. */
const mayType = computed(() => !!props.order?.total?.currency || currencyKnown.value)

const how = ref<'refunded' | 'exchanged' | 'closed'>('refunded')
const amount = ref('')
const method = ref<Method>('cash')
const reference = ref('')
const note = ref('')
const bad = ref(false)
const failure = ref('')
const saving = ref(false)
watch(open, (on) => {
  if (!on) return
  how.value = props.item.kind === 'exchange' ? 'exchanged' : 'refunded'
  amount.value = minorToText(props.order?.total?.amount, props.order?.total?.currency ?? currency.value)
  method.value = 'cash'
  reference.value = note.value = failure.value = ''
  bad.value = false
}, { immediate: true })
const hows = computed(() => (['refunded', 'exchanged', 'closed'] as const).map((v) => ({ value: v, label: t(`returns.resolve.${v}`) })))
const methods = computed(() => (['cash', 'wallet', 'bank', 'gateway', 'store_credit'] as const).map((v) => ({ value: v, label: t(`returns.method.${v}`) })))

async function submit() {
  const minor = parseMinorUnits(amount.value, undefined, props.order?.total?.currency ?? currency.value)
  bad.value = how.value === 'refunded' && (minor === null || minor > (props.order?.total?.amount ?? Infinity))
  if (bad.value || saving.value || (how.value === 'refunded' && !mayType.value)) return
  saving.value = true
  failure.value = ''
  try {
    const res = await call(useApi().POST('/returns/{return}/resolve', {
      params: { ...inWorkspace(), path: { return: props.item.id } },
      body: {
        resolution: how.value,
        ...(how.value === 'refunded' ? { refund_amount: minor!, refund_method: method.value, refund_reference: reference.value.trim() || null } : {}),
        ...(note.value.trim() ? { note: note.value.trim() } : {}),
      },
    }))
    open.value = false
    emit('settled', res.data ?? null)
  } catch (e) {
    failure.value = explain(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('returns.resolve.title')" :dismissible="!saving">
    <form id="settle-return" class="space-y-4" novalidate @submit.prevent="submit">
      <UiSelect v-model="how" :label="t('returns.resolve.how')" :options="hows" />
      <template v-if="how === 'refunded'">
        <CurrencyNotice v-if="!mayType" />
        <UiInput v-model="amount" dir="ltr" inputmode="decimal" :disabled="!mayType" :label="t('returns.resolve.amount')" :suffix="order?.total?.currency ?? currency" :hint="order ? t('returns.resolve.amountHint', { total: formatMoney(order.total, locale) }) : undefined" :error="bad ? t('returns.resolve.amountBad') : undefined" />
        <UiSelect v-model="method" :label="t('returns.resolve.method')" :options="methods" />
        <UiInput v-model="reference" dir="auto" maxlength="128" :label="t('returns.resolve.reference')" />
      </template>
      <UiInput v-model="note" dir="auto" maxlength="500" :label="t('returns.panel.note')" />
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template #footer>
      <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="settle-return" :disabled="how === 'refunded' && !mayType" :loading="saving">{{ t('returns.resolve.save') }}</UiButton>
    </template>
  </UiModal>
</template>
