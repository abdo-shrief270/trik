<script setup lang="ts">
import { attemptKeys } from '../utils/ops'
import { addressRequestErrorKey, addressRequestState } from '../utils/address'

/**
 * "Ask for address": Trik asks the customer on WhatsApp, reads the reply and saves a clear address on the order
 * (POST /orders/{id}/address-request, #108). Shows where the latest request stands. While one is open the API sends
 * nothing again and returns it (200), so a second press is harmless.
 *
 * Needs `orders.orders.update` and `inbox.conversations.reply`, and an order still waiting for confirmation: without
 * them the state is shown, the button is not.
 */
const props = defineProps<{ orderId: string; pending: boolean; refreshKey?: number }>()
const emit = defineEmits<{ asked: [] }>()
const { t } = useI18n()
const toast = useToast()
const { can } = usePermissions()

const path = computed(() => ({ ...inWorkspace(), path: { order: props.orderId } }))
const { data: request, refresh } = useAsyncData(
  () => `address-request:${props.orderId}`,
  async () => {
    try {
      return (await call(useApi().GET('/orders/{order}/address-request', { params: path.value }))).data ?? null
    } catch {
      return null // the state line is extra: without it the button still works
    }
  },
  { watch: [() => props.orderId, () => props.refreshKey] },
)

const state = computed(() => addressRequestState(request.value))
const canAsk = computed(() => props.pending && can('orders.orders.update') && can('inbox.conversations.reply'))
// One Idempotency-Key per attempt: a retry after a timeout reuses it (one WhatsApp message at most).
const keys = attemptKeys()
const sending = ref(false)
const failure = ref<{ message: string; rules: boolean } | null>(null)

async function ask() {
  sending.value = true
  failure.value = null
  try {
    let status = 0
    const data = await call(useApi().POST('/orders/{order}/address-request', {
      params: { ...path.value, header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor(props.orderId) } },
    }).then((res) => {
      status = res.response.status
      return res
    }))
    keys.done()
    request.value = data.data ?? request.value
    // 201: a message went out. 200: a request was already open, nothing was sent again.
    if (status === 201) toast.success(t('orders.ask.sent'))
    else toast.info(t('orders.ask.already'))
    emit('asked')
  } catch (e) {
    keys.failed(e instanceof ApiError ? e.problem : null)
    const key = e instanceof ApiError ? addressRequestErrorKey(e.problem) : null
    const message = key ? t(key) : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
    // Stays on screen next to the button (a toast is gone before the seller has fixed the cause).
    failure.value = { message, rules: key === 'orders.ask.errors.window-closed' }
    void refresh()
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <div v-if="state || canAsk">
    <p v-if="state" class="flex items-start gap-2 text-caption" :class="{ info: 'text-info', success: 'text-success', warning: 'text-warning', neutral: 'text-muted' }[state.tone]">
      <UiIcon :name="state.tone === 'success' ? 'checkCircle' : state.tone === 'warning' ? 'alert' : state.tone === 'info' ? 'clock' : 'info'" :size="16" class="mt-0.5 shrink-0" />{{ t(state.key) }}
    </p>
    <div v-if="canAsk && !state?.open" :class="state ? 'mt-3' : ''">
      <UiButton size="sm" variant="secondary" :loading="sending" @click="ask"><UiIcon name="inbox" :size="15" />{{ t(state ? 'orders.ask.again' : 'orders.ask.button') }}</UiButton>
      <p class="mt-1.5 text-caption text-muted">{{ t('orders.ask.hint') }}</p>
    </div>
    <UiAlert v-if="failure" tone="warning" live="assertive" class="mt-3">
      {{ failure.message }}
      <NuxtLink v-if="failure.rules && can('confirmation.settings.view')" to="/confirmations/settings" class="font-semibold underline underline-offset-2">{{ t('board.rules') }}</NuxtLink>
    </UiAlert>
  </div>
</template>
