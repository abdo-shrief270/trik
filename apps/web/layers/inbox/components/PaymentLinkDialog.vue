<script setup lang="ts">
import type { components } from '~/types/api'
import type { Order } from '../composables/useInbox'

type PaymentLink = components['schemas']['PaymentLink']

/**
 * A payment link for the open order (feature `payment_links`, permission `payments.links.create`): the open link with
 * its state, or a new one that is created and sent in the chat with one press. Nothing goes out before that press.
 */
const props = defineProps<{ order: Order | null }>()
const open = defineModel<boolean>({ default: false })
const emit = defineEmits<{ sent: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const { timeZone } = useWorkspaceSettings()

const links = ref<PaymentLink[] | null>(null)
const failed = ref<ApiError | null>(null)
const problem = ref('')
const busy = ref<'create' | 'send' | 'cancel' | null>(null)
const current = computed(() => links.value?.find((l) => l.status === 'open') ?? null)
const last = computed(() => (current.value ? null : links.value?.[0] ?? null))
const money = (l: PaymentLink) => formatMoney({ amount: l.amount, currency: l.currency }, locale.value)
const TONE = { open: 'warn', paid: 'ok', failed: 'bad', expired: 'mute', cancelled: 'mute', refunded: 'mute' } as const

function explain(e: unknown) {
  if (!(e instanceof ApiError)) return t('errors.generic')
  for (const key of [`inbox.pay.errors.${e.code}`, `inbox.errors.${e.code}`]) if (te(key)) return t(key)
  return t(problemMessageKey(e.problem))
}
async function load() {
  const id = props.order?.id
  if (!id) return
  failed.value = null
  try {
    const res = await call(useApi().GET('/orders/{order}/payment-links', { params: { ...inWorkspace(), path: { order: id } } }))
    if (props.order?.id === id) links.value = res.data
  } catch (e) {
    if (!links.value) failed.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  }
}
useLive('orders', load, { when: () => !!open.value })
watch([open, () => props.order?.id], ([on]) => {
  links.value = null
  problem.value = ''
  if (on) void load()
}, { immediate: true })

const make = useAttempt(async (key: string, order: string) => (await call(useApi().POST('/orders/{order}/payment-links', {
  params: { header: { ...inWorkspace().header, 'Idempotency-Key': key }, path: { order } }, body: { purpose: 'order', send: true },
}))).data)

async function act(kind: NonNullable<typeof busy.value>, fn: () => Promise<unknown>) {
  if (busy.value) return
  busy.value = kind
  problem.value = ''
  try {
    await fn()
  } catch (e) {
    problem.value = explain(e)
    // someone else made, paid or cancelled it: show how it stands now
    if (e instanceof ApiError && e.status === 409) void load()
  } finally {
    busy.value = null
  }
}
const done = () => {
  toast.success(t('inbox.pay.sent'))
  open.value = false
  emit('sent')
}
const create = () => act('create', async () => {
  const link = await make.run(props.order!.id)
  if (!link) return
  if (link.sent) return done()
  // made, but not sent (the chat window closed meanwhile): keep it here to copy
  links.value = [link, ...(links.value ?? [])]
  problem.value = t('inbox.pay.created')
})
const send = () => act('send', async () => {
  await call(useApi().POST('/payment-links/{link}/send', { params: { ...inWorkspace(), path: { link: current.value!.id } } }))
  done()
})
const cancel = () => act('cancel', async () => {
  await call(useApi().POST('/payment-links/{link}/cancel', { params: { ...inWorkspace(), path: { link: current.value!.id } } }))
  toast.success(t('inbox.pay.cancelled'))
  await load()
})
async function copy() {
  try {
    await navigator.clipboard.writeText(current.value?.url ?? '')
    toast.success(t('inbox.pay.copied'))
  } catch {
    toast.error(t('errors.generic'))
  }
}
</script>

<template>
  <CustomerToolDialog v-model="open" size="sm" :title="t('inbox.pay.title', { n: orderNo(order?.number) })" :dismissible="!busy">
    <div class="space-y-3" data-payment-link>
      <p class="text-muted">{{ t('inbox.pay.body') }}</p>
      <UiErrorState v-if="failed" compact :message="explain(failed)" :request-id="failed.problem.requestId" @retry="load" />
      <UiSkeleton v-else-if="!links" class="h-14 w-full" />
      <div v-else-if="current ?? last" class="rounded-card border border-line px-3 py-2.5">
        <p class="flex flex-wrap items-center gap-2"><UiIcon name="card" :size="16" class="text-muted" /><bdi class="font-semibold">{{ money((current ?? last)!) }}</bdi><UiChip :tone="TONE[(current ?? last)!.status]">{{ t(`inbox.pay.status.${(current ?? last)!.status}`) }}</UiChip></p>
        <p v-if="current" class="mt-1 text-caption text-muted">{{ t('inbox.pay.expires', { when: formatDateTime(current.expires_at, locale, timeZone) }) }}</p>
        <div v-if="current" class="mt-2 flex flex-wrap gap-2">
          <UiButton v-if="current.url" size="sm" variant="secondary" @click="copy"><UiIcon name="copy" :size="14" />{{ t('inbox.pay.copy') }}</UiButton>
          <UiButton size="sm" variant="danger-quiet" :loading="busy === 'cancel'" :disabled="!!busy" @click="cancel">{{ t('inbox.pay.cancel') }}</UiButton>
        </div>
      </div>
      <UiAlert v-if="problem" tone="warning" live="assertive">{{ problem }}</UiAlert>
    </div>
    <template #footer>
      <UiButton variant="ghost" :disabled="!!busy" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton v-if="current" class="max-md:flex-1" :loading="busy === 'send'" :disabled="!!busy" @click="send"><UiIcon name="send" :size="16" />{{ t(current.sent ? 'inbox.pay.resend' : 'inbox.pay.send') }}</UiButton>
      <UiButton v-else class="max-md:flex-1" :loading="busy === 'create'" :disabled="!!busy || !links" data-create-link @click="create">{{ t('inbox.pay.createSend') }}</UiButton>
    </template>
  </CustomerToolDialog>
</template>
