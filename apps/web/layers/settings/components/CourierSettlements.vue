<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import type { components } from '~/types/api'

/** S17, settlements (#202): what each courier paid, read from its API or a CSV, matched to the orders. */
type Settlement = components['schemas']['CourierSettlement']
type Account = components['schemas']['CourierAccount']
const props = defineProps<{ accounts: Account[]; name: (provider: string) => string; current?: string }>()
const emit = defineEmits<{ open: [row: Settlement] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const canManage = computed(() => can('couriers.settlements.manage'))
const list = ref<Settlement[]>([])
const next = ref<string | null>(null)
const loading = ref(true)
const failed = ref(false)
async function load(more = false) {
  const ws = session.workspaceId
  loading.value = true
  failed.value = false
  try {
    const res = await call(useApi().GET('/couriers/settlements', { params: { ...inWorkspace(), query: { per_page: 10, ...(more && next.value ? { cursor: next.value } : {}) } } }))
    if (ws !== session.workspaceId) return
    list.value = more ? [...list.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    failed.value = !more
  } finally {
    loading.value = false
  }
}
watch(() => session.workspaceId, () => void load(), { immediate: true })
useLive('settlements', async () => {
  const ws = session.workspaceId
  if (loading.value) return
  const res = await call(useApi().GET('/couriers/settlements', { params: { ...inWorkspace(), query: { per_page: 10 } } }))
  if (ws !== session.workspaceId) return
  if (list.value.length <= res.data.length) next.value = res.meta?.next_cursor ?? null
  list.value = firstPageOver(list.value, res.data, !!res.meta?.next_cursor)
})
const columns = computed<SettingsColumn[]>(() => [
  { id: 'reference', label: t('shippingPage.paid.reference'), primary: true }, { id: 'courier', label: t('shippingPage.score.courier') }, { id: 'on', label: t('shippingPage.paid.on') }, { id: 'from', label: t('shippingPage.paid.from') },
  { id: 'lines', phone: 'line', phoneLabel: true, label: t('shippingPage.paid.lines'), numeric: true }, { id: 'unmatched', phone: 'line', phoneLabel: true, label: t('shippingPage.paid.unmatched'), numeric: true },
  { id: 'cash', phone: 'line', phoneLabel: true, label: t('shippingPage.paid.cash'), numeric: true }, { id: 'fees', phone: 'line', phoneLabel: true, label: t('shippingPage.paid.fees'), numeric: true }, { id: 'net', phone: 'end', label: t('shippingPage.paid.net'), numeric: true },
])
const money = (amount: number, currency: string) => formatMoney({ amount, currency }, locale.value)

// ---- read a period from the courier, or a CSV
const readable = computed(() => props.accounts.filter((a) => a.status === 'active' && a.capabilities?.includes('settlements')))
const dialog = ref<'sync' | 'csv' | null>(null)
const accountId = ref('')
const { timeZone } = useWorkspaceSettings()
const day = (back: number) => addDays(todayIn(timeZone.value), -back)
const range = reactive({ from: day(30), to: day(0) })
watch(timeZone, () => Object.assign(range, { from: day(30), to: day(0) }))
const file = ref<File | null>(null)
const reference = ref('')
const problem = ref('')
const { busy, run, message } = useSettingsAction()
let once = inWorkspaceOnce()
function start(kind: 'sync' | 'csv') {
  accountId.value = (kind === 'sync' ? readable.value : props.accounts)[0]?.id ?? ''
  file.value = null
  reference.value = ''
  problem.value = ''
  once = inWorkspaceOnce()
  dialog.value = kind
}
const explain = (e: unknown): true => {
  problem.value = e instanceof ApiError && e.status === 422 ? t('shippingPage.paid.badFile') : e instanceof ApiError && e.code === 'courier-unavailable' ? t('connect.errors.courier-unavailable', { name: '' }) : message(e)
  return true
}
async function submit() {
  problem.value = ''
  if (dialog.value === 'csv' && !file.value) { problem.value = t('shippingPage.paid.noFile'); return }
  if (dialog.value === 'sync' && (!range.from || !range.to || range.to < range.from)) { problem.value = t('shippingPage.paid.badRange'); return }
  await run('submit', async () => {
    if (dialog.value === 'sync') await call(useApi().POST('/couriers/accounts/{account}/settlements/sync', { params: { ...inWorkspace(), path: { account: accountId.value } }, body: { from: range.from, to: range.to } }))
    else {
      const f = file.value!
      await call(useApi().POST('/couriers/settlements', {
        params: { header: { ...once.header } },
        body: { account_id: accountId.value, file: f as unknown as string } as never,
        bodySerializer: () => {
          const form = new FormData()
          form.append('account_id', accountId.value)
          form.append('file', f, f.name)
          if (reference.value.trim()) form.append('reference', reference.value.trim())
          return form
        },
      }))
    }
    dialog.value = null
    await load()
  }, t('shippingPage.paid.done'), explain)
}
</script>

<template>
  <SettingsCard id="settlements" :title="t('shippingPage.paid.title')" :description="t('shippingPage.paid.sub')">
    <template v-if="canManage && accounts.length" #actions>
      <UiButton v-if="readable.length" size="sm" variant="secondary" @click="start('sync')"><UiIcon name="refresh" :size="14" />{{ t('shippingPage.paid.sync') }}</UiButton>
      <UiButton size="sm" variant="secondary" @click="start('csv')"><UiIcon name="upload" :size="14" />{{ t('shippingPage.paid.csv') }}</UiButton>
    </template>
    <SettingsTable
:caption="t('shippingPage.paid.title')" :columns="columns" :rows="list" :stack-below="700" clickable :current="current" :loading="loading && !list.length" :error="failed" :skeleton-rows="3"
      :loaded="list.length" :has-more="!!next" :loading-more="loading" @load-more="load(true)" @row-click="emit('open', $event)"
    >
      <template #cell-reference="{ row }"><button type="button" class="relative font-medium text-indigo hit-44 hover:underline" dir="ltr" @click="emit('open', row)">{{ row.reference }}</button></template>
      <template #cell-courier="{ row }"><bdi>{{ name(row.provider) }}</bdi></template>
      <template #cell-on="{ row }">{{ row.settled_on ? formatDate(row.settled_on, locale, 'short', 'UTC') : '—' }}</template>
      <template #cell-from="{ row }">{{ row.source === 'csv' ? 'CSV' : 'API' }}</template>
      <template #cell-lines="{ row }">{{ formatNumber(row.lines, locale) }}</template>
      <template #cell-unmatched="{ row }"><span :class="row.lines > row.matched ? 'font-semibold text-danger' : ''">{{ formatNumber(row.lines - row.matched, locale) }}</span></template>
      <template #cell-cash="{ row }"><bdi>{{ money(row.cod_collected, row.currency) }}</bdi></template>
      <template #cell-fees="{ row }"><bdi>{{ money(row.fees, row.currency) }}</bdi></template>
      <template #cell-net="{ row }"><bdi class="font-semibold">{{ money(row.net, row.currency) }}</bdi></template>
      <template #empty><UiEmptyState compact :title="t('shippingPage.paid.empty')" :body="t('shippingPage.paid.emptyBody')" /></template>
      <template #error><UiErrorState compact :message="t('errors.generic')" @retry="load()" /></template>
    </SettingsTable>
  </SettingsCard>
  <UiModal :model-value="dialog !== null" :title="t(dialog === 'csv' ? 'shippingPage.paid.csv' : 'shippingPage.paid.sync')" @update:model-value="dialog = $event ? dialog : null">
    <form id="settlement-form" class="flex flex-col gap-3" novalidate @submit.prevent="submit">
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
      <UiSelect v-model="accountId" :label="t('shippingPage.score.courier')" :options="(dialog === 'sync' ? readable : accounts).map((a) => ({ value: a.id, label: `${name(a.provider)} · ${a.label}` }))" />
      <div v-if="dialog === 'sync'" class="grid grid-cols-2 gap-3"><UiDateField v-model="range.from" :label="t('shippingPage.paid.rangeFrom')" :max="range.to" /><UiDateField v-model="range.to" :label="t('shippingPage.paid.rangeTo')" :min="range.from" /></div>
      <template v-else>
        <label class="flex flex-col gap-1.5 text-caption font-medium">{{ t('shippingPage.paid.file') }}<input type="file" accept=".csv,text/csv" class="text-body font-normal file:me-3 file:rounded-control file:border file:border-line-strong file:bg-surface file:px-3 file:py-1.5" @change="file = ($event.target as HTMLInputElement).files?.[0] ?? null"></label>
        <p class="text-caption text-muted">{{ t('shippingPage.paid.fileHint') }}</p>
        <UiInput v-model="reference" :label="t('shippingPage.paid.reference')" maxlength="128" dir="ltr" />
      </template>
    </form>
    <template #footer>
      <UiButton variant="secondary" @click="dialog = null">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="settlement-form" :loading="busy === 'submit'">{{ t(dialog === 'csv' ? 'shippingPage.paid.import' : 'shippingPage.paid.read') }}</UiButton>
    </template>
  </UiModal>
</template>
