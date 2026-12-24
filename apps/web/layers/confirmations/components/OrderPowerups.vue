<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * The confirmation power-ups on one order (#190–#194): a hold to release, the deposit (ask, record the transfer with
 * its proof, waive, see the proof) and, on the order page, the ladder's attempts and what they cost. Functional for now
 * (the design pass comes later). Each part shows only where its feature is on and the member may use it.
 */
type Order = components['schemas']['Order']
type Deposit = components['schemas']['Deposit']
type Attempt = components['schemas']['ConfirmationAttempt']

const props = defineProps<{ order: Order; compact?: boolean }>()
const emit = defineEmits<{ changed: [] }>()
const { t, te, locale } = useI18n()
const when = useWhen()
const toast = useToast()
const session = useSessionStore()
const { can } = usePermissions()
const { optIn } = useFeatures()
const explain = (e: unknown) => t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
const money = (m?: { amount: number; currency: string } | null) => formatMoney(m, locale.value)
const path = computed(() => ({ ...inWorkspace(), path: { order: props.order.id } }))
const pending = computed(() => ['new', 'confirming', 'awaiting_deposit'].includes(props.order.status))
const depositsOn = computed(() => optIn('deposits'))

const { data: deposit, refresh: reloadDeposit } = useAsyncData(
  () => `deposit:${session.workspaceId}:${props.order.id}:${props.order.deposit?.status ?? ''}`,
  async (): Promise<Deposit | null> => {
    if (!depositsOn.value || !props.order.deposit) return null
    try {
      return (await call(useApi().GET('/orders/{order}/deposit', { params: path.value }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [depositsOn], default: () => null },
)

const { data: attempts } = useAsyncData(
  () => `attempts:${session.workspaceId}:${props.order.id}:${props.order.status}:${props.order.needs_call?.reason ?? ''}`,
  async (): Promise<{ list: Attempt[]; cost: { amount: number; currency: string } }> => {
    if (props.compact) return { list: [], cost: { amount: 0, currency: 'EGP' } }
    try {
      const res = await call(useApi().GET('/orders/{order}/attempts', { params: path.value }))
      return { list: res.data ?? [], cost: { amount: Math.round(res.meta?.cost_egp?.amount_minor ?? 0), currency: res.meta?.cost_egp?.currency ?? 'EGP' } }
    } catch {
      return { list: [], cost: { amount: 0, currency: 'EGP' } }
    }
  },
  { default: () => ({ list: [], cost: { amount: 0, currency: 'EGP' } }) },
)

async function done(message: string) {
  toast.success(message)
  await reloadDeposit()
  emit('changed')
}

// Hold (#190, #198)
const releasing = ref(false)
async function release() {
  releasing.value = true
  try {
    await call(useApi().POST('/orders/{order}/hold/release', { params: path.value, body: {} }))
    await done(t('powerups.hold.released'))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    releasing.value = false
  }
}

// Ask for a deposit (#191)
const asking = ref(false)
async function ask(method: 'manual' | 'link') {
  asking.value = true
  try {
    const res = await call(useApi().POST('/orders/{order}/deposit', { params: { ...inWorkspaceOnce(), path: { order: props.order.id } }, body: { method } }))
    await done(res.data?.message === 'sent' ? t('powerups.deposit.askedSent') : t('powerups.deposit.asked'))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    asking.value = false
  }
}

// Record the transfer with its proof (#192)
const receiving = ref(false)
const via = ref<'instapay' | 'wallet' | 'bank' | 'cash' | 'other'>('instapay')
const note = ref('')
const proof = ref<File | null>(null)
const proofError = ref('')
const saving = ref(false)
const viaOptions = computed(() => (['instapay', 'wallet', 'bank', 'cash', 'other'] as const).map((v) => ({ value: v, label: t(`powerups.deposit.via.${v}`) })))
function pick(e: Event) {
  const f = (e.target as HTMLInputElement).files?.[0] ?? null
  proofError.value = f && !['image/jpeg', 'image/png', 'image/webp'].includes(f.type) ? t('powerups.deposit.proofType') : ''
  proof.value = proofError.value ? null : f
}
async function received() {
  if (!proof.value) {
    proofError.value = t('powerups.deposit.proofNeeded')
    return
  }
  saving.value = true
  const file = proof.value
  try {
    await call(useApi().POST('/orders/{order}/deposit/received', {
      params: path.value,
      body: { via: via.value, proof: file as unknown as string },
      bodySerializer: () => {
        const form = new FormData()
        form.append('via', via.value)
        if (note.value.trim()) form.append('note', note.value.trim())
        form.append('proof', file, file.name)
        return form
      },
    }))
    receiving.value = false
    note.value = ''
    proof.value = null
    await done(t('powerups.deposit.receivedDone'))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    saving.value = false
  }
}

// Waive (#191)
const waiving = ref(false)
const waiveReason = ref('')
async function waive() {
  if (waiveReason.value.trim().length < 2) return
  saving.value = true
  try {
    await call(useApi().POST('/orders/{order}/deposit/waive', { params: path.value, body: { reason: waiveReason.value.trim() } }))
    waiving.value = false
    waiveReason.value = ''
    await done(t('powerups.deposit.waivedDone'))
  } catch (e) {
    toast.error(explain(e))
  } finally {
    saving.value = false
  }
}

// The proof: fetched with the session (it is never a public link), opened in a new tab
async function openProof() {
  try {
    const file = await call(useApi().GET('/orders/{order}/deposit/proof', { params: path.value, parseAs: 'blob' }))
    const url = URL.createObjectURL(file)
    window.open(url, '_blank', 'noopener')
    setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (e) {
    toast.error(explain(e))
  }
}

const depositOpen = computed(() => deposit.value?.status === 'requested' || deposit.value?.status === 'expired')
const visible = computed(() => !!props.order.hold || (depositsOn.value && (!!props.order.deposit || (pending.value && props.order.payment_method === 'cod' && can('payments.deposits.record')))) || attempts.value.list.length > 0)
const outcomeName = (a: Attempt) => (!a.outcome ? '' : te(`powerups.outcome.${a.outcome}`) ? t(`powerups.outcome.${a.outcome}`) : te(`board.callReason.${a.outcome}`) ? t(`board.callReason.${a.outcome}`) : '')
const stepName = (a: Attempt) => t(`powerups.attempts.step.${a.step ?? 'first'}`)
</script>

<template>
  <section v-if="visible" class="flex flex-col gap-3" :aria-label="t('powerups.title')">
    <!-- Held: nothing goes out and it can't be confirmed until someone releases it -->
    <div v-if="order.hold" class="rounded-control bg-danger-bg px-3 py-2.5 text-danger">
      <p class="flex items-start gap-2 font-semibold"><UiIcon name="alert" :size="18" class="mt-0.5 shrink-0" />{{ t(`powerups.hold.reason.${order.hold.reason === 'duplicate' ? 'duplicate' : 'risk_hold'}`) }}</p>
      <p class="mt-1 text-caption">{{ t('powerups.hold.body') }}</p>
      <UiButton v-if="can('confirmation.holds.release')" size="sm" variant="secondary" class="mt-3" :loading="releasing" @click="release">{{ t('powerups.hold.release') }}</UiButton>
    </div>

    <!-- Deposit -->
    <div v-if="depositsOn && (order.deposit || (pending && order.payment_method === 'cod' && can('payments.deposits.record')))" class="rounded-card border border-line bg-surface" :class="compact ? 'px-3 py-2.5' : 'p-4'">
      <h3 class="flex items-center gap-1 font-semibold">{{ t('powerups.deposit.title') }}<UiHelp :title="t('powerups.deposit.title')" :text="t('powerups.deposit.help')" :href="helpUrl('confirmation-rules', locale)" /></h3>
      <template v-if="deposit">
        <p class="mt-2 flex flex-wrap items-center gap-2 text-body">
          <bdi class="font-semibold tabular-nums" dir="ltr">{{ money(deposit.amount) }}</bdi>
          <UiBadge :tone="deposit.status === 'paid' ? 'success' : deposit.status === 'requested' ? 'warning' : 'neutral'">{{ t(`powerups.deposit.status.${deposit.status}`) }}</UiBadge>
          <span class="text-caption text-muted">{{ t(`powerups.deposit.method.${deposit.method}`) }}</span>
        </p>
        <p v-if="deposit.status === 'requested' && deposit.expires_at" class="mt-1 text-caption text-muted">{{ t('powerups.deposit.expires', { at: when(deposit.expires_at) }) }}</p>
        <p v-if="deposit.gateway === 'fake'" class="mt-1 text-caption text-warning">{{ t('powerups.deposit.fake') }}</p>
        <p v-if="deposit.link_url" class="mt-1 truncate text-caption" dir="ltr"><a :href="deposit.link_url" target="_blank" rel="noopener" class="text-indigo underline">{{ deposit.link_url }}</a></p>
        <p v-if="deposit.received_via" class="mt-1 text-caption text-muted">{{ t('powerups.deposit.receivedVia', { via: t(`powerups.deposit.via.${deposit.received_via}`) }) }}</p>
        <p v-if="deposit.waive_reason" class="mt-1 text-caption text-muted">{{ t('powerups.deposit.waivedBecause') }}: <bdi>{{ deposit.waive_reason }}</bdi></p>
        <div class="mt-3 flex flex-wrap gap-2">
          <UiButton v-if="deposit.has_proof" size="sm" variant="ghost" @click="openProof"><UiIcon name="eye" :size="15" />{{ t('powerups.deposit.proof') }}</UiButton>
          <UiButton v-if="depositOpen && can('payments.deposits.record')" size="sm" @click="receiving = !receiving">{{ t('powerups.deposit.markReceived') }}</UiButton>
          <UiButton v-if="depositOpen && can('payments.deposits.waive')" size="sm" variant="secondary" @click="waiving = !waiving">{{ t('powerups.deposit.waive') }}</UiButton>
        </div>
      </template>
      <div v-else-if="pending && can('payments.deposits.record')" class="mt-2">
        <p class="text-caption text-muted">{{ t('powerups.deposit.none') }}</p>
        <div class="mt-3 flex flex-wrap gap-2">
          <UiButton size="sm" variant="secondary" :loading="asking" @click="ask('manual')">{{ t('powerups.deposit.askManual') }}</UiButton>
          <UiButton v-if="optIn('deposit_links')" size="sm" variant="ghost" :disabled="asking" @click="ask('link')">{{ t('powerups.deposit.askLink') }}</UiButton>
        </div>
      </div>

      <form v-if="receiving" class="mt-4 space-y-3 border-t border-line pt-4" novalidate @submit.prevent="received">
        <UiSelect v-model="via" :label="t('powerups.deposit.viaLabel')" :options="viaOptions" />
        <div class="flex flex-col gap-1.5">
          <label for="deposit-proof" class="text-caption font-semibold">{{ t('powerups.deposit.proofLabel') }}</label>
          <input id="deposit-proof" type="file" accept="image/jpeg,image/png,image/webp" class="text-caption" @change="pick">
          <p v-if="proofError" role="alert" class="text-caption text-danger">{{ proofError }}</p>
        </div>
        <UiInput v-model="note" :label="t('powerups.deposit.noteLabel')" :hint="t('powerups.deposit.noteHint')" />
        <div class="flex justify-end gap-2">
          <UiButton variant="ghost" size="sm" @click="receiving = false">{{ t('orders.discard') }}</UiButton>
          <UiButton type="submit" size="sm" :loading="saving">{{ t('powerups.deposit.save') }}</UiButton>
        </div>
      </form>
      <form v-if="waiving" class="mt-4 space-y-3 border-t border-line pt-4" novalidate @submit.prevent="waive">
        <UiInput v-model="waiveReason" :label="t('powerups.deposit.waiveReason')" />
        <div class="flex justify-end gap-2">
          <UiButton variant="ghost" size="sm" @click="waiving = false">{{ t('orders.discard') }}</UiButton>
          <UiButton type="submit" size="sm" :loading="saving" :disabled="waiveReason.trim().length < 2">{{ t('powerups.deposit.waive') }}</UiButton>
        </div>
      </form>
    </div>

    <!-- The ladder: each step and what it cost (#194) -->
    <div v-if="!compact && attempts.list.length" class="rounded-card border border-line bg-surface" :class="compact ? 'px-3 py-2.5' : 'p-4'">
      <h3 class="flex items-center justify-between gap-2 font-semibold">
        <span>{{ t('powerups.attempts.title') }}</span>
        <span class="text-caption font-normal text-muted tabular-nums" dir="ltr">{{ t('powerups.attempts.cost', { amount: money(attempts.cost) }) }}</span>
      </h3>
      <ol class="mt-3 space-y-1.5 text-caption">
        <li v-for="a in attempts.list" :key="a.id" class="flex flex-wrap items-center gap-x-2">
          <UiIcon :name="a.channel === 'call' ? 'call' : 'inbox'" :size="14" class="text-muted" />
          <span class="font-medium">{{ stepName(a) }}</span>
          <span v-if="outcomeName(a)" class="text-muted">· {{ outcomeName(a) }}</span>
          <span class="ms-auto text-caption text-muted">{{ when.cell(a.created_at) }}</span>
        </li>
      </ol>
    </div>
  </section>
</template>
