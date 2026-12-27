<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import type { components } from '~/types/api'
import { validateCourierForm, type CourierErrors } from '../../../orders/utils/ops'
import { kgToGrams, updatesBody, updatesForm, type ShippingRate } from '../../utils/shipping'
import type { Provider } from '../../components/ConnectionPanel.vue'

/**
 * S16 and S17, shipping on one page: the delivery rates (selling in chat), what the customer hears on the way, the
 * courier accounts, the scorecard and the settlements (couriers). Each part shows where its feature is on and the role
 * may see it. The updates and the default weight wait for "Save changes"; a rate and an account save in their panel.
 */
type CourierAccount = components['schemas']['CourierAccount']
type Settlement = components['schemas']['CourierSettlement']
const { t, locale } = useI18n()
const session = useSessionStore()
const confirm = useConfirm()
const { can } = usePermissions()
const { enabled } = useFeatures()
useHead({ title: () => `${t('settingsNav.shipping')} · ${t('brand.name')}` })
const show = computed(() => ({
  rates: enabled('chat_commerce') && can('selling.settings.view'),
  couriers: enabled('couriers') && can('couriers.accounts.view'),
  scorecard: enabled('couriers') && can('couriers.scorecard.view'),
  settlements: enabled('couriers') && can('couriers.settlements.view'),
}))
const manage = computed(() => ({ rates: can('selling.settings.manage'), updates: can('couriers.settings.manage'), couriers: can('couriers.accounts.manage') }))

// ---- customer updates
const updates = useAsyncData(() => `couriers-settings:${session.workspaceId}`, async () => updatesForm((await call(useApi().GET('/couriers/settings', { params: inWorkspace() }))).data), { watch: [() => session.workspaceId] })
const loadProblem = computed(() => { const e: unknown = updates.error.value?.cause ?? updates.error.value; return e instanceof ApiError ? e : null })
const form = useSettingsDraft(() => (updates.data.value ? { ...updates.data.value } : null))
const { loaded: numbersLoaded, numbers } = useWhatsAppNumbers()
const { templates, known } = useApprovedTemplates(() => form.draft.value?.numberId)
/** A message this edit left with a template that isn't approved in its language: said at the field, and not saved. One that was wrong before stops nothing else. */
const outOfLanguage = computed(() => known.value && !!form.draft.value && !!form.base.value && changedOutOfLanguage(form.draft.value, form.base.value as typeof form.draft.value, templates.value, enabled('couriers')).length > 0)

// ---- rates, with the weight a product without one gets
const rates = ref<ShippingRate[]>([])
const ratesState = reactive({ loading: true, error: null as string | null })
const weight = ref('')
const savedWeight = ref('')
async function loadRates() {
  if (!show.value.rates) return
  const ws = session.workspaceId
  ratesState.loading = true
  ratesState.error = null
  try {
    const all: ShippingRate[] = []
    let cursor: string | undefined
    do {
      const res = await call(useApi().GET('/selling/shipping-rates', { params: { ...inWorkspace(), query: { per_page: 100, ...(cursor ? { cursor } : {}) } } }))
      all.push(...res.data)
      cursor = res.meta?.next_cursor ?? undefined
    } while (cursor && all.length < 500)
    const settings = (await call(useApi().GET('/selling/settings', { params: inWorkspace() }))).data
    if (ws !== session.workspaceId) return
    rates.value = all
    if (weight.value === savedWeight.value) weight.value = String(settings.default_weight_grams)
    savedWeight.value = String(settings.default_weight_grams)
  } catch (e) {
    if (!rates.value.length) ratesState.error = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    ratesState.loading = false
  }
}
const weightDirty = computed(() => show.value.rates && String(weight.value) !== savedWeight.value)
const weightOk = computed(() => /^\d+$/.test(String(weight.value).trim()) && kgToGrams(String(Number(weight.value) / 1000)) !== null)

// ---- courier accounts
const accounts = ref<CourierAccount[]>([])
const providers = ref<Provider[]>([])
const accountsState = reactive({ loading: true, error: null as string | null })
const shipments = ref<Record<string, number>>({})
async function loadAccounts() {
  if (!show.value.couriers) return
  const ws = session.workspaceId
  accountsState.loading = true
  accountsState.error = null
  try {
    const res = await call(useApi().GET('/couriers/accounts', { params: inWorkspace() }))
    if (ws !== session.workspaceId) return
    accounts.value = res.data
    providers.value = res.meta?.providers ?? []
  } catch (e) {
    if (!accounts.value.length) accountsState.error = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    accountsState.loading = false
  }
  if (!show.value.scorecard) return
  try {
    const res = await call(useApi().GET('/couriers/scorecard', { params: { ...inWorkspace(), query: { group: 'courier' } } }))
    if (ws === session.workspaceId) shipments.value = Object.fromEntries(res.data.map((r) => [r.provider, r.shipments]))
  } catch { /* the column stays empty */ }
}
watch([() => session.workspaceId, () => show.value.rates], ([ws], before) => { if (ws !== before?.[0]) { rates.value = []; weight.value = savedWeight.value = '' } void loadRates() }, { immediate: true })
watch([() => session.workspaceId, () => show.value.couriers], () => { accounts.value = []; void loadAccounts() }, { immediate: true })
useLive('selling', loadRates, { when: () => show.value.rates })
useLive('couriers', loadAccounts, { when: () => show.value.couriers })
const courierName = (key: string) => providers.value.find((p) => p.key === key)?.name ?? accounts.value.find((a) => a.provider === key)?.name ?? key.replace(/^./, (c) => c.toUpperCase())
const free = computed(() => providers.value.filter((p) => !accounts.value.some((a) => a.provider === p.key && a.status === 'active')))
const broken = computed(() => accounts.value.find((a) => a.status === 'active' && a.last_error))
const accountColumns = computed<SettingsColumn[]>(() => [
  { id: 'courier', label: t('shippingPage.score.courier'), primary: true }, { id: 'status', phone: 'end', label: t('settingsUi.status') }, { id: 'can', phone: 'foot', label: t('connect.can') },
  ...(show.value.scorecard ? [{ id: 'shipments', phone: 'line' as const, phoneLabel: true, label: t('shippingPage.shipments90'), numeric: true }] : []),
])

// ---- the end panel: a rate, an account or a settlement
type Picked = { kind: 'rate'; rate: ShippingRate | null } | { kind: 'account'; account: CourierAccount | null } | { kind: 'settlement'; row: Settlement }
const { item, panel, dirty, open } = useDirtyPanel<Picked>()
const pickedRate = computed(() => (item.value?.kind === 'rate' ? item.value.rate?.id : undefined))
const { busy, run } = useSettingsAction()
async function rateSaved(rate: ShippingRate) {
  rates.value = rates.value.some((r) => r.id === rate.id) ? rates.value.map((r) => (r.id === rate.id ? rate : r)) : [...rates.value, rate]
  await open({ kind: 'rate', rate }, true)
}
const toggleRate = (rate: ShippingRate, active: boolean) => run(rate.id, async () => {
  const res = await call(useApi().PATCH('/selling/shipping-rates/{rate}', { params: { ...inWorkspace(), path: { rate: rate.id } }, body: { active } as never }))
  rates.value = rates.value.map((r) => (r.id === rate.id ? res.data : r))
}, t('settingsUi.saved'))
async function removeRate(rate: ShippingRate) {
  if (!(await confirm({ title: t('rates.deleteTitle'), body: t('rates.deleteBody'), confirmLabel: t('settingsUi.delete'), tone: 'danger' }))) return
  await run('remove', async () => {
    await call(useApi().DELETE('/selling/shipping-rates/{rate}', { params: { ...inWorkspace(), path: { rate: rate.id } } }))
    rates.value = rates.value.filter((r) => r.id !== rate.id)
    if (pickedRate.value === rate.id) await open(undefined, true)
  }, t('rates.deleted'))
}
async function accountSaved() {
  await loadAccounts()
  const id = item.value?.kind === 'account' ? item.value.account?.id : undefined
  const account = accounts.value.find((a) => a.id === id)
  await open(account ? { kind: 'account', account } : undefined, true)
}
async function accountRemoved(id: string) {
  accounts.value = accounts.value.filter((a) => a.id !== id)
  await open(undefined, true)
}

// ---- save
const errors = ref<CourierErrors>({})
const tried = ref(false)
/** Templates the API refused in their language, by message (`delivered`, `rescue`, `review`). */
const refused = ref<Record<string, string>>({})
const refusedTexts = useRefusedTemplates()
watch(form.draft, (f) => { refused.value = {}; if (tried.value && f) errors.value = validateCourierForm(f) }, { deep: true })
const changes = computed(() => (form.base.value && form.draft.value ? countNested({ ...form.base.value } as Record<string, unknown>, { ...form.draft.value } as Record<string, unknown>) : 0) + (weightDirty.value ? 1 : 0))
async function save() {
  tried.value = true
  errors.value = form.draft.value ? validateCourierForm(form.draft.value) : {}
  if (Object.keys(errors.value).length || outOfLanguage.value || (weightDirty.value && !weightOk.value)) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    if (form.dirty.value && form.draft.value) {
      const saved = updatesForm((await call(useApi().PUT('/couriers/settings', { params: inWorkspace(), body: updatesBody(form.draft.value) }))).data)
      updates.data.value = saved
      form.commit(saved)
    }
    if (weightDirty.value) {
      const res = await call(useApi().PUT('/selling/settings', { params: inWorkspace(), body: { default_weight_grams: Number(weight.value) } }))
      weight.value = savedWeight.value = String(res.data.default_weight_grams)
    }
    tried.value = false
  }, t('shippingPage.saved'), (e) => {
    const texts = refusedTexts(e)
    if (!texts) return undefined
    // `updates.delivered.template_name`, `rescue.template_name`
    refused.value = Object.fromEntries(Object.entries(texts).map(([field, text]) => [field.split('.').at(-2) ?? field, text]))
    void nextTick(() => focusFirstInvalid(document))
    return t('rulesPage.fix')
  })
}
function discard() {
  form.reset()
  weight.value = savedWeight.value
  tried.value = false
  errors.value = {}
  refused.value = {}
}
const sections = computed(() => [
  ...(show.value.rates ? [{ id: 'rates', label: t('shippingPage.tabs.rates'), count: rates.value.length || null }] : []),
  { id: 'updates', label: t('shippingPage.updates') },
  ...(show.value.couriers ? [{ id: 'couriers', label: t('shippingPage.tabs.couriers'), count: accounts.value.length || null }] : []),
  ...(show.value.scorecard ? [{ id: 'scorecard', label: t('shippingPage.score.title') }] : []),
  ...(show.value.settlements ? [{ id: 'settlements', label: t('shippingPage.paid.title') }] : []),
])
const settlementFacts = computed(() => {
  if (item.value?.kind !== 'settlement') return []
  const r = item.value.row
  const money = (amount: number) => formatMoney({ amount, currency: r.currency }, locale.value)
  return [
    { label: t('shippingPage.paid.on'), value: r.settled_on ? formatDate(r.settled_on, locale.value) : null },
    { label: t('shippingPage.paid.from'), value: r.source === 'csv' ? 'CSV' : 'API' },
    { label: t('shippingPage.paid.lines'), value: formatNumber(r.lines, locale.value) },
    { label: t('shippingPage.paid.matched'), value: formatNumber(r.matched, locale.value) },
    { label: t('shippingPage.paid.cash'), value: money(r.cod_collected) },
    { label: t('shippingPage.paid.fees'), value: money(r.fees) },
    { label: t('shippingPage.paid.net'), value: money(r.net) },
  ]
})
</script>

<template>
  <SettingsFrame
    v-model:aside-open="panel" :subtitle="t('shippingPage.sub')" wide panel permission="couriers.settings.view" :aside-label="t('settingsNav.shipping')"
    :dirty="manage.updates || manage.rates ? changes : undefined" :saving="busy === 'save'" @save="save" @discard="discard"
  >
    <template #tabs><SettingsJump :key="sections.map((s) => s.id).join()" :label="t('settingsNav.shipping')" :sections="sections" /></template>
    <UiAlert v-if="broken" tone="danger" :title="t('connect.lastErrorTitle', { name: courierName(broken.provider) })">
      {{ t('shippingPage.brokenBody') }}
      <template v-if="manage.couriers" #action><UiButton size="sm" variant="secondary" @click="open({ kind: 'account', account: broken })">{{ t('connect.replace') }}</UiButton></template>
    </UiAlert>

    <ShippingRates v-if="show.rates" v-model:weight="weight" :rates="rates" :loading="ratesState.loading" :error="ratesState.error" :current="pickedRate" :can-manage="manage.rates" :saving="busy" @open="open({ kind: 'rate', rate: $event })" @toggle="toggleRate" @remove="removeRate" @retry="loadRates" />

    <UiEmptyState v-if="loadProblem?.status === 404" icon="truck" :title="t('shipping.unavailable.title')" :body="t('shipping.unavailable.body')" />
    <UiErrorState v-else-if="updates.error.value" :message="t(loadProblem ? problemMessageKey(loadProblem.problem) : 'errors.generic')" :request-id="loadProblem?.problem.requestId" @retry="updates.refresh()" />
    <UiSkeleton v-else-if="!form.draft.value" class="h-96" />
    <template v-else>
      <UiAlert v-if="!manage.updates" tone="info">{{ t('shipping.readOnly') }}</UiAlert>
      <UiAlert v-if="numbersLoaded && !numbers.length" tone="warning" :title="t('shipping.noNumber.title')">
        {{ t('shipping.noNumber.body') }}
        <template #action><UiButton to="/settings/whatsapp" size="sm" variant="secondary">{{ t('settingsNav.whatsapp') }}</UiButton></template>
      </UiAlert>
      <ShippingUpdates v-model="form.draft.value" :read-only="!manage.updates" :errors="errors" :refused="refused" />
    </template>

    <SettingsCard v-if="show.couriers" id="couriers" :title="t('shippingPage.accounts.title')" :description="t('shippingPage.accounts.sub')">
      <template v-if="manage.couriers && free.length" #actions><UiButton size="sm" variant="secondary" data-new-account @click="open({ kind: 'account', account: null })"><UiIcon name="plus" :size="14" />{{ t('connect.new.courier') }}</UiButton></template>
      <SettingsTable :caption="t('shippingPage.accounts.title')" :columns="accountColumns" :rows="accounts" :stack-below="600" clickable :current="item?.kind === 'account' ? item.account?.id : undefined" :loading="accountsState.loading && !accounts.length" :error="!!accountsState.error" :skeleton-rows="2" @row-click="open({ kind: 'account', account: $event })">
        <template #cell-courier="{ row }"><button type="button" class="relative text-start font-medium hit-44 hover:text-indigo" data-account @click="open({ kind: 'account', account: row })"><bdi>{{ courierName(row.provider) }}</bdi></button> <UiChip v-if="row.is_default" tone="info">{{ t('connect.isDefault') }}</UiChip><span class="block text-caption font-normal text-muted"><bdi>{{ row.label }}</bdi></span></template>
        <template #cell-status="{ row }"><UiChip :tone="row.status !== 'active' ? 'mute' : row.last_error ? 'bad' : 'ok'">{{ t(row.status !== 'active' ? 'connect.off' : row.last_error ? 'connect.problem' : 'connect.on') }}</UiChip></template>
        <template #cell-can="{ row }"><span class="flex flex-wrap gap-1.5"><UiChip v-for="c in row.capabilities?.filter((x) => x !== 'bulk_labels')" :key="c">{{ t(`connect.capabilities.${c}`) }}</UiChip></span></template>
        <template #cell-shipments="{ row }">{{ formatNumber(shipments[row.provider] ?? 0, locale) }}</template>
        <template #empty><UiEmptyState compact icon="truck" :title="t('shippingPage.accounts.empty')" :body="t('shippingPage.accounts.emptyBody')"><UiButton v-if="manage.couriers && free.length" size="sm" @click="open({ kind: 'account', account: null })">{{ t('connect.new.courier') }}</UiButton></UiEmptyState></template>
        <template #error><UiErrorState compact :message="accountsState.error ?? ''" @retry="loadAccounts" /></template>
      </SettingsTable>
      <template #footer>{{ t('shippingPage.accounts.note') }}</template>
    </SettingsCard>
    <CourierScorecard v-if="show.scorecard" :name="courierName" />
    <CourierSettlements v-if="show.settlements" :accounts="accounts" :name="courierName" :current="item?.kind === 'settlement' ? item.row.id : undefined" @open="open({ kind: 'settlement', row: $event })" />

    <template v-if="item" #aside>
      <ShippingRatePanel v-if="item.kind === 'rate'" :key="item.rate?.id ?? 'new'" :rate="item.rate" :may-edit="manage.rates" :default-weight="Number(savedWeight) || 500" @close="open(undefined)" @saved="rateSaved" @remove="removeRate" @dirty="dirty = $event" />
      <ConnectionPanel v-else-if="item.kind === 'account'" :key="item.account?.id ?? 'new'" kind="courier" :account="item.account" :providers="item.account ? providers : free" :may-edit="manage.couriers" @close="open(undefined)" @saved="accountSaved" @removed="accountRemoved" @dirty="dirty = $event" />
      <UiEndPanel v-else :title="item.row.reference" :subtitle="courierName(item.row.provider)" @close="open(undefined)">
        <SettingsCard :title="t('shippingPage.paid.details')" :level="3" padded><SettingsFacts :facts="settlementFacts" /></SettingsCard>
        <SettingsCard v-if="item.row.unmatched?.length" :title="t('shippingPage.paid.unmatched')" :description="t('shippingPage.paid.unmatchedHint')" :level="3" padded>
          <ul class="flex flex-col gap-1 text-caption" dir="ltr"><li v-for="n in item.row.unmatched" :key="n" class="select-all">{{ n }}</li></ul>
        </SettingsCard>
      </UiEndPanel>
    </template>
  </SettingsFrame>
</template>
