<script setup lang="ts">
import type { ContactProfile } from '../../contacts/utils/customers'
import { BLOCK_PERMISSION, REASON_MAX, isBlocked, reasonError, type SafetyContact } from '../utils/customerSafety'

/**
 * "Block this customer?" and "Unblock?" (W62, W62-M; #72): a dialog from `md`, a bottom sheet on a phone. It says
 * what a block does before it is done, names the orders it leaves open, takes an optional reason (500 characters),
 * sends the request itself and answers the new profile. Blocked already: the same dialog asks to unblock.
 *
 *   <CustomerBlockDialog v-model="blocking" :contact="customer" @done="(profile) => (customer = profile)" />
 *
 * `contact`: `{ id, name, phone?, blocked?, flags? }` (a `ContactProfile` fits). Emits `done` with the updated
 * `ContactProfile` after a block, an unblock, and after "Undo" in the toast. Renders nothing for a role without
 * `contacts.contacts.block`. A failure stays in the dialog, above the buttons, with the reason kept.
 */
const props = defineProps<{ contact: SafetyContact | null }>()
const emit = defineEmits<{ done: [profile: ContactProfile] }>()
const open = defineModel<boolean>({ default: false })
const { t, locale } = useI18n()
const formId = useId() // more than one of these can be in the document: the button must send its own form
const toast = useToast()
const { can } = usePermissions()
const actions = useCustomerSafety(() => props.contact?.id)

const allowed = computed(() => can(BLOCK_PERMISSION))
const name = computed(() => props.contact?.name || t('contacts.noName'))
/** The variant is fixed while the dialog is open: the answer must not turn "Block" into "Unblock" under the hand. */
const unblocking = ref(false)
const reason = ref('')
const attempted = ref(false)
const field = ref<{ focus: () => void } | null>(null)
watch(open, async (v) => {
  if (!v) return
  unblocking.value = isBlocked(props.contact)
  reason.value = ''
  attempted.value = false
  actions.error.value = ''
  await nextTick()
  await nextTick()
  field.value?.focus()
})
const reasonProblem = computed(() => (attempted.value && reasonError('block', reason.value) ? t('forms.tooLong') : undefined))
const block = computed(() => (props.contact?.blocked && typeof props.contact.blocked === 'object' ? props.contact.blocked : null))

// the orders that stay open: a courtesy note, read while the dialog is open
const orders = useOpenOrders(() => props.contact?.id, () => open.value && allowed.value && !unblocking.value)
const firstOrder = computed(() => orders.value[0] ?? null)

async function submit() {
  attempted.value = true
  if (reasonError('block', reason.value)) return
  const profile = await actions.block(reason.value)
  if (!profile) return
  open.value = false
  emit('done', profile)
  toast.success(t('customers.block.done'), { action: { label: t('ui.undo'), onClick: () => void undo() } })
}
/** "Undo" in the toast: unblock again, quietly; a failure is a toast (the dialog is closed by then). */
async function undo() {
  const profile = await actions.unblock()
  if (profile) {
    emit('done', profile)
    toast.success(t('customers.block.undone'))
  } else if (actions.error.value) {
    toast.error(actions.error.value)
  }
}
async function unblock() {
  const profile = await actions.unblock()
  if (!profile) return
  open.value = false
  emit('done', profile)
  toast.success(t('customers.block.undone'))
}
</script>

<template>
  <CustomerToolDialog v-if="allowed && contact" v-model="open" :title="t(unblocking ? 'customerSafety.unblock.title' : 'customers.block.title', { name })" :dismissible="!actions.busy.value">
    <!-- unblock -->
    <div v-if="unblocking" class="space-y-3">
      <ul class="space-y-1.5">
        <li v-for="line in ['messages', 'inbox']" :key="line" class="flex gap-2.5">
          <UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" /><span>{{ t(`customerSafety.unblock.${line}`) }}</span>
        </li>
      </ul>
      <div v-if="block" class="rounded-card border border-line px-3 py-2.5">
        <p class="text-caption text-muted">{{ t('customerSafety.unblock.blockedOn', { date: formatDate(block.at, locale, 'medium') }) }}</p>
        <p v-if="block.reason" class="mt-0.5 break-words" dir="auto">{{ block.reason }}</p>
      </div>
      <UiAlert v-if="actions.error.value" tone="danger" live="assertive">{{ actions.error.value }}</UiAlert>
    </div>

    <!-- block -->
    <form v-else :id="formId" class="space-y-3.5" novalidate @submit.prevent="submit">
      <ul class="space-y-1.5">
        <li v-for="line in ['stops', 'hides']" :key="line" class="flex gap-2.5">
          <UiIcon name="x" :size="16" class="mt-0.5 shrink-0 text-danger" />
          <span><strong class="font-semibold">{{ t(`customerSafety.block.${line}.lead`) }}</strong> {{ t(`customerSafety.block.${line}.rest`) }}</span>
        </li>
        <li v-for="line in ['received', 'whatsapp']" :key="line" class="flex gap-2.5">
          <UiIcon name="check" :size="16" class="mt-0.5 shrink-0 text-success" /><span>{{ t(`customerSafety.block.${line}`) }}</span>
        </li>
      </ul>
      <div v-if="firstOrder" class="flex gap-2.5 rounded-card border border-warning/30 bg-warning-bg px-3 py-2.5 text-caption text-warning" data-open-orders>
        <UiIcon name="alert" :size="16" class="mt-px shrink-0" />
        <i18n-t v-if="orders.length === 1" keypath="customerSafety.block.openOrder" tag="p" scope="global">
          <template #order><strong class="font-semibold"><bdi dir="ltr">#{{ orderNo(firstOrder.number) }}</bdi></strong></template>
          <template #detail><bdi>{{ formatMoney(firstOrder.total, locale) }}</bdi>{{ t('customers.listJoin') }}{{ t(`order.status.${firstOrder.status}`) }}</template>
        </i18n-t>
        <p v-else>{{ t(`customerSafety.block.openOrders.${pluralForm(orders.length, locale)}`, { n: formatNumber(orders.length, locale) }) }}</p>
      </div>
      <UiTextarea
        ref="field" v-model="reason" :label="t('customerSafety.block.reason')" :placeholder="t('customerSafety.block.reasonExample')" :hint="t('customerSafety.teamOnly')"
        :error="reasonProblem" :maxlength="REASON_MAX" :rows="3" dir="auto" :disabled="actions.busy.value"
      />
      <UiAlert v-if="actions.error.value" tone="danger" live="assertive">{{ actions.error.value }}</UiAlert>
    </form>

    <template #footer>
      <p v-if="!unblocking" class="order-last w-full text-center text-caption text-muted md:order-none md:me-auto md:w-auto md:self-center md:text-start">{{ t('customerSafety.block.canUnblock') }}</p>
      <UiButton variant="ghost" :disabled="actions.busy.value" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="unblocking" class="max-md:flex-1" :loading="actions.busy.value" data-confirm @click="unblock">{{ t('customers.block.undo') }}</UiButton>
      <UiButton v-else class="max-md:flex-1" type="submit" :form="formId" variant="danger" :loading="actions.busy.value" data-confirm>{{ t('customers.block.confirm') }}</UiButton>
    </template>
  </CustomerToolDialog>
</template>
