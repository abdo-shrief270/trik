<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import type { components } from '~/types/api'
import { withCurrent } from '../../../confirmations/utils/rules'
import type { Provider } from '../../components/ConnectionPanel.vue'
import { depositBody, depositForm, offerBody, offerForm, validateDeposit, validateOffer, type DepositErrors, type OfferErrors } from '../../utils/payments'

/**
 * S18, payments: the seller's own gateway accounts, what a deposit asks for (it moved here from the confirmation rules:
 * the same settings, PUT /confirmation/settings), and the offer to pay now instead of on delivery. Trik never holds
 * money and never sees a card: customers pay on the gateway's page.
 */
type Account = components['schemas']['PaymentAccount']
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, optIn } = useFeatures()
useHead({ title: () => `${t('settingsNav.payments')} · ${t('brand.name')}` })
const showLinks = computed(() => enabled('payment_links') && can('payments.accounts.view'))
const showDeposits = computed(() => optIn('deposits') && can('confirmation.settings.view'))
const mayLinks = computed(() => can('payments.accounts.manage'))
const mayDeposits = computed(() => can('confirmation.settings.manage'))

// ---- accounts
const accounts = ref<Account[]>([])
const providers = ref<Provider[]>([])
const state = reactive({ loading: true, error: null as string | null })
async function loadAccounts() {
  if (!showLinks.value) return
  const ws = session.workspaceId
  state.loading = true
  state.error = null
  try {
    const res = await call(useApi().GET('/payments/accounts', { params: inWorkspace() }))
    if (ws !== session.workspaceId) return
    accounts.value = res.data
    providers.value = res.meta?.gateways ?? []
  } catch (e) {
    if (!accounts.value.length) state.error = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    state.loading = false
  }
}
watch([() => session.workspaceId, showLinks], () => { accounts.value = []; void loadAccounts() }, { immediate: true })
useLive('payments', loadAccounts, { when: () => showLinks.value })
const free = computed(() => providers.value.filter((p) => !accounts.value.some((a) => a.provider === p.key && a.status === 'active')))
const nameOf = (a: Account) => a.name ?? providers.value.find((p) => p.key === a.provider)?.name ?? a.provider
const gateway = computed(() => { const a = accounts.value.find((x) => x.is_default && x.status === 'active'); return a ? nameOf(a) : null })
const columns = computed<SettingsColumn[]>(() => [{ id: 'gateway', label: t('connect.provider.gateway'), primary: true }, { id: 'status', phone: 'end', label: t('settingsUi.status') }, { id: 'can', phone: 'foot', label: t('connect.can'), phoneEmpty: (a) => !(a as Account).capabilities?.length }])
const { item, panel, dirty, open } = useDirtyPanel<Account>()
async function accountSaved(a: Account | components['schemas']['CourierAccount']) {
  await loadAccounts()
  await open(accounts.value.find((x) => x.id === a.id), true)
}
async function accountRemoved(id: string) {
  accounts.value = accounts.value.filter((a) => a.id !== id)
  await open(undefined, true)
}

// ---- the two forms on one save bar
const deposits = useAsyncData(() => `deposit-settings:${session.workspaceId}:${showDeposits.value}`, async () => {
  if (!showDeposits.value) return null
  const s = (await call(useApi().GET('/confirmation/settings', { params: inWorkspace() }))).data
  return { saved: s.deposits, at: s.risk_actions?.deposit_at ?? null }
}, { watch: [showDeposits, () => session.workspaceId] })
const offer = useAsyncData(() => `payment-settings:${session.workspaceId}:${showLinks.value}`, async () => (showLinks.value ? (await call(useApi().GET('/payments/settings', { params: inWorkspace() }))).data : null), { watch: [showLinks, () => session.workspaceId] })
// the forms are written with the currency's decimals: once it is known
const { currency, currencyKnown, currencyFailed } = useWorkspaceSettings()
const depositDraft = useSettingsDraft(() => (deposits.data.value && currencyKnown.value ? { ...depositForm(deposits.data.value.saved, currency.value) } : null))
const offerDraft = useSettingsDraft(() => (offer.data.value && currencyKnown.value ? { ...offerForm(offer.data.value, currency.value) } : null))
const d = depositDraft.draft
const o = offerDraft.draft
const depositErrors = ref<DepositErrors>({})
const offerErrors = ref<OfferErrors>({})
const { busy, run } = useSettingsAction()
async function save() {
  depositErrors.value = d.value ? validateDeposit(d.value, currency.value) : {}
  offerErrors.value = o.value ? validateOffer(o.value, currency.value) : {}
  if (Object.keys(depositErrors.value).length || Object.keys(offerErrors.value).length) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    if (depositDraft.dirty.value && d.value) {
      const res = await call(useApi().PUT('/confirmation/settings', { params: inWorkspace(), body: { deposits: depositBody(d.value, currency.value) } as components['schemas']['ConfirmationSettings'] }))
      deposits.data.value = { saved: res.data.deposits, at: res.data.risk_actions?.deposit_at ?? null }
      depositDraft.commit({ ...depositForm(res.data.deposits, currency.value) })
    }
    if (offerDraft.dirty.value && o.value) {
      offer.data.value = (await call(useApi().PUT('/payments/settings', { params: inWorkspace(), body: offerBody(o.value, currency.value) }))).data
      offerDraft.commit({ ...offerForm(offer.data.value, currency.value) })
    }
  }, t('settingsUi.saved'))
}
function discard() {
  depositDraft.reset()
  offerDraft.reset()
  depositErrors.value = {}
  offerErrors.value = {}
}
// the guide of this page (Help › Guide to this page), else the closest one there is
const guide = computed(() => helpUrl(helpTopicForPath('/settings/payments') ?? 'confirmation-rules', locale.value))
const hours = (current: string) => withCurrent([1, 6, 12, 24, 48, 72], Number(current)).map((h) => ({ value: String(h), label: t(`rules.hours.${pluralForm(h, locale.value)}`, { n: h }) }))
const blockedBy = computed(() => (!showLinks.value && !showDeposits.value && !can('payments.accounts.view') ? 'payments.accounts.view' : undefined))
const failed = computed(() => deposits.error.value || offer.error.value)
</script>

<template>
  <SettingsFrame
    v-model:aside-open="panel" :subtitle="t('payments.sub')" :feature="['payment_links', 'deposits']" :permission="blockedBy" :panel="item !== undefined" :aside-label="t('settingsNav.payments')"
    :dirty="mayLinks || mayDeposits ? depositDraft.changes.value + offerDraft.changes.value : undefined" :saving="busy === 'save'" @save="save" @discard="discard"
  >
    <SettingsCard v-if="showLinks" :title="t('payments.accounts')">
      <template v-if="mayLinks && free.length" #actions><UiButton size="sm" variant="secondary" data-new-account @click="open(null)"><UiIcon name="plus" :size="14" />{{ t('connect.new.gateway') }}</UiButton></template>
      <SettingsTable :caption="t('payments.accounts')" :columns="columns" :rows="accounts" :stack-below="520" clickable :current="item?.id" :loading="state.loading && !accounts.length" :error="!!state.error" :skeleton-rows="1" @row-click="open($event)">
        <template #cell-gateway="{ row }"><button type="button" class="relative text-start font-medium hit-44 hover:text-indigo" data-account @click="open(row)"><bdi>{{ nameOf(row) }}</bdi></button> <UiChip v-if="row.is_default" tone="info">{{ t('connect.isDefault') }}</UiChip><span class="block text-caption font-normal text-muted"><bdi>{{ row.label }}</bdi></span></template>
        <template #cell-status="{ row }"><UiChip :tone="row.status !== 'active' ? 'mute' : row.last_error ? 'bad' : 'ok'">{{ t(row.status !== 'active' ? 'connect.off' : row.last_error ? 'connect.problem' : 'connect.on') }}</UiChip></template>
        <template #cell-can="{ row }"><span class="flex flex-wrap gap-1.5"><UiChip v-for="c in row.capabilities" :key="c">{{ t(`connect.capabilities.${c}`) }}</UiChip><span v-if="!row.capabilities?.length">—</span></span></template>
        <template #empty><UiEmptyState compact icon="card" :title="t('payments.empty')" :body="t('payments.emptyBody')"><UiButton v-if="mayLinks && free.length" size="sm" @click="open(null)">{{ t('connect.new.gateway') }}</UiButton></UiEmptyState></template>
        <template #error><UiErrorState compact :message="state.error ?? ''" @retry="loadAccounts" /></template>
      </SettingsTable>
      <template #footer>{{ t('payments.note') }}</template>
    </SettingsCard>

    <UiErrorState v-if="failed" :message="t('errors.generic')" @retry="deposits.refresh(); offer.refresh()" />
    <CurrencyNotice v-if="showDeposits || showLinks" />
    <SettingsCard v-if="d" id="deposits" :title="t('powerups.settings.deposits.title')" :description="t('payments.deposit.sub')">
      <template #actions><UiHelp :title="t('powerups.settings.deposits.title')" :text="t('powerups.deposit.help')" :href="guide" /></template>
      <SettingsRow :label="t('powerups.settings.deposits.mode')" auto>
        <template #hint>
          <i18n-t :keypath="deposits.data.value?.at ? 'payments.deposit.at' : 'payments.deposit.never'" scope="global"><template #n>{{ deposits.data.value?.at }}</template><template #rules><NuxtLink to="/confirmations/settings#risk" class="text-indigo hover:underline">{{ t('settingsNav.confirmation') }}</NuxtLink></template></i18n-t>
        </template>
        <UiSegmented v-model="d.mode" :label="t('powerups.settings.deposits.mode')" :options="[{ value: 'percent', label: t('powerups.settings.deposits.percent'), disabled: !mayDeposits }, { value: 'fixed', label: t('powerups.settings.deposits.fixed'), disabled: !mayDeposits }]" />
      </SettingsRow>
      <SettingsRow :label="d.mode === 'fixed' ? t('payments.amount') : t('powerups.settings.deposits.share')" :hint="t('payments.deposit.amountHint')" auto>
        <UiInput v-if="d.mode === 'fixed'" v-model="d.amount" class="w-full md:w-36" :label="t('payments.amount')" hide-label :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" :error="depositErrors.amount ? t('payments.errors.money') : undefined" :disabled="!mayDeposits" />
        <UiInput v-else v-model="d.percent" class="w-full md:w-36" :label="t('powerups.settings.deposits.share')" hide-label suffix="%" inputmode="numeric" dir="ltr" :error="depositErrors.percent ? t('payments.errors.percent') : undefined" :disabled="!mayDeposits" />
      </SettingsRow>
      <SettingsRow :label="t('payments.deposit.how')" auto>
        <div class="flex flex-col gap-2">
          <UiCheckbox v-if="optIn('deposit_links')" v-model="d.link" :label="gateway ? t('payments.deposit.linkFrom', { name: gateway }) : t('payments.deposit.link')" :disabled="!mayDeposits" />
          <UiCheckbox :model-value="true" :label="t('payments.deposit.transfer')" disabled />
        </div>
      </SettingsRow>
      <SettingsRow :label="t('powerups.settings.deposits.instructions')" :hint="t('payments.deposit.instructionsHint')" stack>
        <UiTextarea v-model="d.instructions" class="w-full" :label="t('powerups.settings.deposits.instructions')" hide-label :rows="3" :maxlength="500" dir="auto" :placeholder="t('payments.deposit.placeholder')" :disabled="!mayDeposits" />
      </SettingsRow>
      <SettingsRow :label="t('payments.deposit.time')" :hint="t('payments.deposit.timeHint')">
        <UiSelect v-model="d.expiry" class="w-full" :label="t('payments.deposit.time')" hide-label :options="hours(d.expiry)" :disabled="!mayDeposits" />
      </SettingsRow>
    </SettingsCard>
    <UiSkeleton v-else-if="showDeposits && !failed && !currencyFailed" class="h-64" />

    <SettingsCard v-if="o" :title="t('payments.offer.title')">
      <SettingsRow :label="t('payments.offer.on')" :hint="t('payments.offer.onHint')" inline><UiSwitch v-model="o.enabled" :label="t('payments.offer.on')" hide-label :disabled="!mayLinks" /></SettingsRow>
      <SettingsRow :label="t('payments.offer.auto')" :hint="t('payments.offer.autoHint')" inline><UiSwitch v-model="o.onConfirm" :label="t('payments.offer.auto')" hide-label :disabled="!mayLinks || !o.enabled" /></SettingsRow>
      <SettingsRow :label="t('payments.offer.discount')" :hint="t('payments.offer.discountHint')" auto>
        <div class="flex w-full flex-wrap items-start gap-2 md:w-auto">
          <UiSegmented v-model="o.type" :label="t('payments.offer.discount')" :options="[{ value: 'percent', label: t('payments.percent'), disabled: !mayLinks }, { value: 'fixed', label: t('payments.fixed'), disabled: !mayLinks }]" />
          <UiInput v-if="o.type === 'percent'" v-model="o.percent" class="w-28" :label="t('payments.percent')" hide-label suffix="%" inputmode="decimal" dir="ltr" :error="offerErrors.percent ? t('payments.errors.half') : undefined" :disabled="!mayLinks || !o.enabled" />
          <UiInput v-else v-model="o.amount" class="w-32" :label="t('payments.amount')" hide-label :prefix="currencyLabel(currency, locale)" inputmode="decimal" dir="ltr" :error="offerErrors.amount ? t('payments.errors.money') : undefined" :disabled="!mayLinks || !o.enabled" />
        </div>
      </SettingsRow>
      <SettingsRow :label="t('payments.offer.hours')"><UiSelect v-model="o.hours" class="w-full" :label="t('payments.offer.hours')" hide-label :options="hours(o.hours)" :disabled="!mayLinks" /></SettingsRow>
      <SettingsRow :label="t('payments.offer.language')" :hint="t('payments.offer.languageHint')" auto><UiSegmented v-model="o.language" :label="t('payments.offer.language')" :options="[{ value: 'ar', label: t('shipping.lang.ar'), disabled: !mayLinks }, { value: 'en', label: t('shipping.lang.en'), disabled: !mayLinks }]" /></SettingsRow>
    </SettingsCard>
    <UiSkeleton v-else-if="showLinks && !failed && !currencyFailed" class="h-64" />
    <template #aside>
      <ConnectionPanel v-if="item !== undefined" :key="item?.id ?? 'new'" kind="gateway" :account="item" :providers="item ? providers : free" :may-edit="mayLinks" @close="open(undefined)" @saved="accountSaved" @removed="accountRemoved" @dirty="dirty = $event" />
      <SettingsNotes v-else :title="t('riskPage.how')" :items="[t('payments.how1'), t('payments.how2'), t('payments.how3')]" :href="guide" />
    </template>
  </SettingsFrame>
</template>
