<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import type { components } from '~/types/api'
import { discountState, type Discount } from '../../utils/selling'

/**
 * S19, selling in chat: receipts, checkout links and the language of what Trik adds (each saved as you switch), the
 * discounts (one opens in the end panel), and the back-in-stock alerts. Delivery fees are in Shipping (S16).
 */
type Settings = components['schemas']['SellingSettings']
const { t, locale } = useI18n()
const session = useSessionStore()
const confirm = useConfirm()
const { can } = usePermissions()
useHead({ title: () => `${t('settingsNav.selling')} · ${t('brand.name')}` })
const canManage = computed(() => can('selling.settings.manage'))
const { data, error, status, refresh } = useAsyncData(() => `selling-settings:${session.workspaceId}`, async () => (await call(useApi().GET('/selling/settings', { params: inWorkspace() }))).data, { watch: [() => session.workspaceId] })
const problem = computed(() => { const e: unknown = error.value?.cause ?? error.value; return e instanceof ApiError ? e : null })
const { busy, run } = useSettingsAction()
const refusedTexts = useRefusedTemplates()
const templateError = ref<string>()
const set = (key: string, body: components['schemas']['SellingSettingsUpdate']) => { templateError.value = undefined; return run(key, async () => { data.value = (await call(useApi().PUT('/selling/settings', { params: inWorkspace(), body }))).data }, t('settingsUi.saved'), (e) => (templateError.value = Object.values(refusedTexts(e) ?? {})[0])) }

// ---- discounts
const discounts = ref<Discount[]>([])
const archived = ref(false)
const list = reactive({ loading: true, error: null as string | null })
async function load() {
  if (!can('selling.settings.view')) return
  const ws = session.workspaceId
  list.loading = true
  list.error = null
  try {
    const all: Discount[] = []
    let cursor: string | undefined
    do {
      const res = await call(useApi().GET('/selling/discounts', { params: { ...inWorkspace(), query: { per_page: 100, ...(archived.value ? { archived: 1 as never } : {}), ...(cursor ? { cursor } : {}) } } }))
      all.push(...res.data)
      cursor = res.meta?.next_cursor ?? undefined
    } while (cursor && all.length < 500)
    if (ws === session.workspaceId) discounts.value = all
  } catch (e) {
    if (!discounts.value.length) list.error = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    list.loading = false
  }
}
watch([archived, () => session.workspaceId, () => can('selling.settings.view')], () => void load(), { immediate: true })
useLive('selling', load, { when: () => can('selling.settings.view') })
const { item, panel, dirty, open } = useDirtyPanel<Discount>()
async function saved(d: Discount) {
  discounts.value = discounts.value.some((x) => x.id === d.id) ? discounts.value.map((x) => (x.id === d.id ? d : x)) : [d, ...discounts.value]
  await open(d, true)
}
const toggle = (d: Discount, active: boolean) => run(d.id, async () => {
  const res = await call(useApi().PATCH('/selling/discounts/{discount}', { params: { ...inWorkspace(), path: { discount: d.id } }, body: { active } }))
  discounts.value = discounts.value.map((x) => (x.id === d.id ? res.data : x))
}, t('settingsUi.saved'))
async function remove(d: Discount) {
  const used = d.used_count > 0
  if (!(await confirm({ title: t(used ? 'discounts.archiveTitle' : 'discounts.deleteTitle', { name: d.name }), body: t(used ? 'discounts.archiveBody' : 'discounts.deleteBody'), confirmLabel: t(used ? 'discounts.archive' : 'settingsUi.delete'), tone: 'danger' }))) return
  await run('remove', async () => {
    await call(useApi().DELETE('/selling/discounts/{discount}', { params: { ...inWorkspace(), path: { discount: d.id } } }))
    await open(undefined, true)
    await load()
  }, t(used ? 'discounts.archived' : 'discounts.deleted'))
}
const { currency, timeZone } = useWorkspaceSettings()
const money = (amount: number) => formatMoney({ amount, currency: currency.value }, locale.value)
const takes = (d: Discount) => {
  if (d.kind === 'free_shipping') return t('discounts.kind.free_shipping')
  if (d.kind === 'fixed') return money(d.value)
  return d.max_discount ? t('discounts.upTo', { percent: `${d.value}%`, max: money(d.max_discount) }) : `${d.value}%`
}
const day = (iso: string) => formatDate(iso, locale.value, 'short', timeZone.value)
const runs = (d: Discount) => (d.starts_at && d.ends_at ? t('discounts.between', { from: day(d.starts_at), to: day(d.ends_at) }) : d.ends_at ? t('discounts.until', { date: day(d.ends_at) }) : d.starts_at ? t('discounts.from', { date: day(d.starts_at) }) : t('discounts.always'))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'discount', label: t('discounts.one'), primary: true }, { id: 'takes', label: t('discounts.takes') }, { id: 'min', phone: 'line', phoneLabel: true, label: t('discounts.minimum'), numeric: true }, { id: 'used', phone: 'line', phoneLabel: true, label: t('discounts.used'), numeric: true },
  { id: 'per', phone: 'line', phoneLabel: true, label: t('discounts.perCustomerShort'), numeric: true }, { id: 'runs', label: t('discounts.runs') }, { id: 'on', phone: 'end', label: t('settingsUi.social.onHead') },
])

// ---- back in stock
const { options, templates } = useApprovedTemplates(() => null)
const templateOptions = computed(() => options(data.value?.back_in_stock_template, t('stockAlerts.noTemplate')))
const setTemplate = (name: string) => set('template', { back_in_stock_template: name || null, back_in_stock_template_language: name ? pickLanguage(approvedLanguages(templates.value, name), data.value?.back_in_stock_template_language ?? data.value?.language) ?? data.value?.back_in_stock_template_language ?? null : null })
const days = ref('')
watch(() => data.value?.stock_alert_days, (v) => { days.value = v === undefined ? '' : String(v) }, { immediate: true })
const daysOk = computed(() => /^\d+$/.test(String(days.value)) && Number(days.value) >= 1 && Number(days.value) <= 90)
const saveDays = () => { if (daysOk.value && Number(days.value) !== data.value?.stock_alert_days) void set('days', { stock_alert_days: Number(days.value) }) }
const setLanguage = (v: string) => { if (v !== data.value?.language) void set('language', { language: v as Settings['language'] }) }
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('selling.sub')" panel wide feature="chat_commerce" permission="selling.settings.view" :aside-label="t('discounts.one')">
    <template v-if="error">
      <UiEmptyState v-if="problem?.status === 404" icon="orders" :title="t('shipping.unavailable.title')" :body="t('selling.unavailable')" />
      <UiErrorState v-else :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" :request-id="problem?.problem.requestId" :retrying="status === 'pending'" @retry="refresh()" />
    </template>
    <template v-else>
      <UiAlert v-if="!canManage" tone="info">{{ t('settingsUi.readOnly') }}</UiAlert>
      <SettingsCard :title="t('selling.carts')" :description="t('selling.savedAsYouSwitch')">
        <template v-if="data">
          <SettingsRow :label="t('selling.receipts')" :hint="t('selling.receiptsHint')" inline><UiSwitch :model-value="data.receipts_enabled" :label="t('selling.receipts')" hide-label :disabled="!canManage" :loading="busy === 'receipts'" @update:model-value="set('receipts', { receipts_enabled: $event })" /></SettingsRow>
          <SettingsRow :label="t('selling.links')" :hint="t('selling.linksHint')" inline><UiSwitch :model-value="data.checkout_links_enabled" :label="t('selling.links')" hide-label :disabled="!canManage" :loading="busy === 'links'" @update:model-value="set('links', { checkout_links_enabled: $event })" /></SettingsRow>
          <SettingsRow :label="t('shipping.language')" :hint="t('selling.languageHint')" auto><UiSegmented :model-value="data.language" :label="t('shipping.language')" :options="[{ value: 'ar', label: t('shipping.lang.ar'), disabled: !canManage }, { value: 'en', label: t('shipping.lang.en'), disabled: !canManage }]" @update:model-value="setLanguage" /></SettingsRow>
        </template>
        <div v-else class="p-4"><UiSkeleton class="h-28" /></div>
      </SettingsCard>

      <SettingsCard :title="t('discounts.title')">
        <template v-if="canManage" #actions><UiButton size="sm" variant="secondary" data-new-discount @click="open(null)"><UiIcon name="plus" :size="14" />{{ t('discounts.new') }}</UiButton></template>
        <SettingsTable :caption="t('discounts.title')" :columns="columns" :rows="discounts" :stack-below="700" clickable :current="item?.id" :loading="list.loading && !discounts.length" :error="!!list.error" :skeleton-rows="3" @row-click="open($event)">
          <template #cell-discount="{ row }"><button type="button" class="relative block text-start font-medium hit-44 hover:text-indigo" data-discount @click="open(row)"><bdi>{{ row.name }}</bdi></button><span class="block text-caption font-normal text-muted">{{ row.automatic ? t('discounts.automatic') : t('discounts.codeWord') }}<template v-if="row.code">&nbsp;<bdi dir="ltr">{{ row.code }}</bdi></template></span></template>
          <template #cell-takes="{ row }"><bdi>{{ takes(row) }}</bdi></template>
          <template #cell-min="{ row }"><bdi>{{ row.min_subtotal ? money(row.min_subtotal) : t('discounts.none') }}</bdi></template>
          <template #cell-used="{ row }">{{ row.usage_limit ? t('discounts.of', { n: formatNumber(row.used_count, locale), all: formatNumber(row.usage_limit, locale) }) : formatNumber(row.used_count, locale) }}</template>
          <template #cell-per="{ row }">{{ row.per_customer_limit ? formatNumber(row.per_customer_limit, locale) : t('discounts.noLimit') }}</template>
          <template #cell-runs="{ row }">{{ runs(row) }}</template>
          <template #cell-on="{ row }">
            <UiChip v-if="!['on', 'off'].includes(discountState(row))" :tone="discountState(row) === 'scheduled' ? 'info' : 'mute'">{{ t(`discounts.state.${discountState(row)}`) }}</UiChip>
            <UiSwitch v-else :model-value="row.active" :label="t('discounts.onOne', { name: row.name })" hide-label :disabled="!canManage" :loading="busy === row.id" @update:model-value="toggle(row, $event)" />
          </template>
          <template #empty><UiEmptyState compact icon="tag" :title="t(archived ? 'discounts.noArchived' : 'discounts.empty')" :body="archived ? undefined : t('discounts.emptyBody')"><UiButton v-if="canManage && !archived" size="sm" @click="open(null)">{{ t('discounts.new') }}</UiButton></UiEmptyState></template>
          <template #error><UiErrorState compact :message="list.error ?? ''" @retry="load" /></template>
        </SettingsTable>
        <template #footer><span class="flex flex-wrap items-center justify-between gap-2"><span>{{ t('discounts.rule') }}</span><button type="button" class="relative text-indigo hit-44 hover:underline" @click="archived = !archived">{{ t(archived ? 'discounts.showCurrent' : 'discounts.showArchived') }}</button></span></template>
      </SettingsCard>

      <SettingsCard :title="t('stockAlerts.title')" :description="t('stockAlerts.sub')">
        <template v-if="data">
          <SettingsRow :label="t('stockAlerts.template')" :hint="t('stockAlerts.templateHint')"><UiSelect :model-value="data.back_in_stock_template ?? ''" class="w-full" :label="t('stockAlerts.template')" hide-label :options="templateOptions" :error="templateError" :disabled="!canManage || busy === 'template'" @update:model-value="setTemplate" /></SettingsRow>
          <SettingsRow :label="t('stockAlerts.keep')" :hint="t('stockAlerts.keepHint')" auto><UiInput v-model="days" class="w-full md:w-28" type="number" inputmode="numeric" min="1" max="90" dir="ltr" :label="t('stockAlerts.keep')" hide-label :suffix="t('rates.dayUnit')" :error="daysOk ? undefined : t('stockAlerts.daysError')" :disabled="!canManage" @change="saveDays" /></SettingsRow>
        </template>
        <StockAlerts v-if="can('selling.carts.manage')" />
      </SettingsCard>
      <UiAlert tone="info">{{ t('selling.fees') }}<template #action><UiButton size="sm" variant="secondary" to="/settings/shipping#rates">{{ t('selling.openRates') }}</UiButton></template></UiAlert>
    </template>
    <template v-if="item !== undefined" #aside><DiscountPanel :key="item?.id ?? 'new'" :discount="item" :may-edit="canManage" @close="open(undefined)" @saved="saved" @remove="remove" @dirty="dirty = $event" /></template>
  </SettingsFrame>
</template>
