<script setup lang="ts">
import type { components } from '~/types/api'
import { addressBody, addressForm, addressLooksComplete, missingAddressFields, type AddressForm } from '../utils/orders'

/**
 * The delivery address (W6): what the customer wrote, what Trik read, how sure it is, and the ways to fix it: edit it
 * here, or ask the customer on WhatsApp. `save` sends the PATCH and says whether it went through.
 */
type Order = components['schemas']['Order']
const props = defineProps<{ order: Order; canUpdate: boolean; pending: boolean; refreshKey: number; save: (body: Record<string, unknown>, done: string) => Promise<boolean> }>()
const emit = defineEmits<{ asked: [] }>()
const editing = defineModel<boolean>('editing', { required: true })
const { t } = useI18n()
const governorates = useGovernorates()
const branches = useBranches()

const form = ref<AddressForm>(addressForm(null))
const tried = ref(false)
const saving = ref(false)
watch(editing, (on) => {
  if (!on) return
  form.value = addressForm(props.order.address)
  tried.value = false
}, { immediate: true })
const missing = computed(() => (tried.value ? missingAddressFields(form.value) : []))
async function submit() {
  // The API only takes a deliverable address (governorate, area, street): say what's missing before sending.
  tried.value = true
  if (missing.value.length || saving.value) return
  saving.value = true
  // A fixed, complete address clears the "needs fix" flag (the API records address_fixed).
  const body: Record<string, unknown> = { address: addressBody(form.value) }
  if (props.order.address?.needs_fix && addressLooksComplete(form.value)) body.address_needs_fix = false
  if (await props.save(body, t('orders.addressSaved'))) editing.value = false
  saving.value = false
}

const needsFix = computed(() => !!props.order.address?.needs_fix || props.order.next_action === 'fix_address')
const branch = computed(() => branches.nameOf(props.order.branch_id))
const fields = computed(() => {
  const a = props.order.address
  if (!a) return []
  const parts = ([
    ['board.governorate', governorates.nameOf(a.governorate)],
    ['orders.area', a.area],
    ['orders.street', a.street],
    ['order.building', a.building],
    ['order.floor', a.floor],
    ['orders.apartment', a.apartment],
    ['orders.landmark', a.landmark],
  ] as const).filter((f): f is [typeof f[0], string] => !!f[1]).map(([key, value]) => ({ key: key as string, value }))
  return branch.value && parts.length ? [...parts, { key: 'branches.one', value: branch.value }] : parts
})
</script>

<template>
  <section class="rounded-card border border-line bg-surface p-4" aria-labelledby="order-address">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 id="order-address" class="text-title font-semibold">{{ t('order.address') }}</h2>
      <span class="flex flex-wrap gap-1">
        <AddressConfidence :address="order.address" />
        <UiChip v-if="needsFix" tone="warn" icon="alert">{{ t('orders.needsFix') }}</UiChip>
        <UiChip v-else-if="order.address?.fixed_at" tone="ok">{{ t('orders.fixed') }}</UiChip>
      </span>
    </div>

    <form v-if="editing" class="mt-3 space-y-3" novalidate @submit.prevent="submit">
      <AddressFields v-model="form" :missing="missing" required />
      <p v-if="missing.length" role="alert" class="text-caption text-danger">{{ t('orders.addressNeeds') }}</p>
      <div class="flex justify-end gap-2 pt-1">
        <UiButton variant="ghost" size="sm" @click="editing = false">{{ t('orders.discard') }}</UiButton>
        <UiButton type="submit" size="sm" :loading="saving">{{ t('orders.saveAddress') }}</UiButton>
      </div>
    </form>
    <template v-else>
      <template v-if="order.address?.raw">
        <p class="mt-2.5 text-caption text-muted">{{ t('orders.asWritten') }}</p>
        <p class="mt-1 rounded-control bg-surface-sunken px-2.5 py-1.5 text-caption break-words" dir="auto">{{ order.address.raw }}</p>
      </template>
      <dl v-if="fields.length" class="mt-3 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-3 gap-y-1 text-caption">
        <template v-for="f in fields" :key="f.key"><dt class="text-muted">{{ t(f.key) }}</dt><dd class="break-words"><bdi>{{ f.value }}</bdi></dd></template>
      </dl>
      <p v-else-if="order.address?.line" class="mt-3"><bdi>{{ order.address.line }}</bdi></p>
      <p v-else-if="!order.address?.raw" class="mt-3 text-muted">{{ t('orders.noAddress') }}</p>
      <p v-if="branch && !fields.length" class="mt-2 text-caption"><span class="text-muted">{{ t('branches.one') }}</span> <bdi>{{ branch }}</bdi></p>

      <div v-if="canUpdate" class="mt-3 flex flex-wrap gap-2">
        <UiButton size="sm" variant="secondary" @click="editing = true"><UiIcon name="edit" :size="14" />{{ t('orders.editAddress') }}</UiButton>
        <UiButton v-if="!order.address?.needs_fix" size="sm" variant="ghost" @click="save({ address_needs_fix: true }, t('orders.flagged'))">{{ t('orders.flag') }}</UiButton>
        <UiButton v-else size="sm" variant="ghost" @click="save({ address_needs_fix: false }, t('orders.unflagged'))">{{ t('orders.unflag') }}</UiButton>
      </div>
      <AddressConfidence :address="order.address" detail class="mt-4 border-t border-line-soft pt-3" />
      <!-- Ask the customer: offered while the address needs fixing; afterwards only the request's outcome shows -->
      <AddressAsk :order-id="order.id" :pending="pending && needsFix" :refresh-key="refreshKey" class="mt-4 border-t border-line-soft pt-3" @asked="emit('asked')" />
    </template>
  </section>
</template>
