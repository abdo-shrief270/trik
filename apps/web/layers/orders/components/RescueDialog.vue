<script setup lang="ts">
import type { components } from '~/types/api'
import { rescheduleDays, rescueAction } from '../utils/returns'

/** Finish a delivery rescue by hand (#196): a new day for the courier, or the order's corrected address. */
type Rescue = components['schemas']['DeliveryRescue'] & { order_id: string; order_number?: string | null }
const props = defineProps<{ rescue: Rescue | null }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const toast = useToast()
const explain = useReturnError()
const { timeZone } = useWorkspaceSettings()
const { can } = usePermissions()

const open = computed({ get: () => !!props.rescue, set: (v) => { if (!v) emit('close') } })
const mode = computed(() => (props.rescue ? rescueAction(props.rescue) : null))
const days = computed(() => rescheduleDays(todayIn(timeZone.value)))
const date = ref('')
const failure = ref('')
const settled = useSettledRescues()
const saving = ref(false)
watch(() => props.rescue?.id, () => {
  const asked = props.rescue?.chosen_date ?? ''
  date.value = asked >= days.value.min && asked <= days.value.max ? asked : days.value.min
  failure.value = ''
})
const orders = useOrdersById(() => (props.rescue && mode.value === 'fix_address' ? [props.rescue.order_id] : []))
const address = computed(() => { const a = props.rescue ? orders.get(props.rescue.order_id)?.address : null; return a?.line || a?.raw || '' })

async function send() {
  if (!props.rescue || saving.value) return
  saving.value = true
  failure.value = ''
  const params = { ...inWorkspace(), path: { order: props.rescue.order_id } }
  try {
    if (mode.value === 'fix_address') await call(useApi().POST('/orders/{order}/shipment/address', { params }))
    else await call(useApi().POST('/orders/{order}/shipment/reschedule', { params, body: { date: date.value } }))
    toast.success(t(mode.value === 'fix_address' ? 'returns.rescue.address.done' : 'returns.rescue.dialog.done'))
    settled.value = { ...settled.value, [props.rescue.id]: mode.value === 'fix_address' ? 'address_updated' : 'rescheduled' }
    emit('done')
    emit('close')
  } catch (e) {
    failure.value = explain(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t(mode === 'fix_address' ? 'returns.rescue.address.title' : 'returns.rescue.dialog.title', { n: orderNo(rescue?.order_number ?? '') })" :dismissible="!saving">
    <template v-if="mode === 'fix_address'">
      <p class="text-muted">{{ t('returns.rescue.address.body') }}</p>
      <template v-if="address"><p class="mt-3 text-caption text-muted">{{ t('returns.rescue.address.now') }}</p><p class="mt-1 rounded-control bg-surface-sunken px-2.5 py-1.5" dir="auto">{{ address }}</p></template>
      <UiButton v-if="rescue && can('orders.orders.update')" class="mt-3" size="sm" variant="secondary" :to="{ path: `/orders/${rescue.order_id}`, query: { edit: 'address' } }"><UiIcon name="edit" :size="14" />{{ t('returns.rescue.address.edit') }}</UiButton>
    </template>
    <UiDateField v-else v-model="date" :label="t('returns.rescue.dialog.date')" :hint="t('returns.rescue.dialog.hint')" :min="days.min" :max="days.max" />
    <UiAlert v-if="failure" tone="danger" live="assertive" class="mt-3">{{ failure }}</UiAlert>
    <template #footer>
      <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton :loading="saving" :disabled="mode !== 'fix_address' && !date" @click="send">{{ t(mode === 'fix_address' ? 'returns.rescue.address.send' : 'returns.rescue.dialog.send') }}</UiButton>
    </template>
  </UiModal>
</template>
