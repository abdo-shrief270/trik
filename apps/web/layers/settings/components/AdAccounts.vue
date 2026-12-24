<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import type { components } from '~/types/api'

/** S22, ad spend (#222): the seller's ad accounts, connected with a token the platform gives (write only), and a CSV instead. */
type Account = components['schemas']['AdAccount']
const { t, te } = useI18n()
const when = useWhen()
const session = useSessionStore()
const confirm = useConfirm()
const { can } = usePermissions()
const canManage = computed(() => can('profit.ad_spend.manage'))
const { data, status, error, refresh } = useAsyncData(() => `ad-accounts:${session.workspaceId}`, async () => call(useApi().GET('/profit/ad-accounts', { params: inWorkspace() })), { watch: [() => session.workspaceId] })
const rows = computed(() => data.value?.data ?? [])
// where Trik cannot read the ad platforms yet, a CSV is the only way in: no button that ends in a refusal
const connectable = computed(() => data.value?.meta?.can_connect !== false)
const columns = computed<SettingsColumn[]>(() => [{ id: 'account', label: t('profitCosts.ads.account'), primary: true }, { id: 'platform', label: t('profitCosts.ads.platform') }, { id: 'status', phone: 'chip', label: t('settingsUi.status') }, { id: 'synced', phoneLabel: true, label: t('profitCosts.ads.synced') }, { id: 'actions', phone: 'foot', label: t('rates.actions'), hideLabel: true, align: 'end', class: 'w-px whitespace-nowrap' }])
const PLATFORMS = ['meta', 'tiktok', 'google', 'snapchat'] as const
const { busy, run, message } = useSettingsAction()
const sync = (a: Account) => run(`sync:${a.id}`, () => call(useApi().POST('/profit/ad-accounts/{account}/sync', { params: { ...inWorkspace(), path: { account: a.id } }, body: {} })), t('profitCosts.ads.syncing'))
async function remove(a: Account) {
  if (!(await confirm({ title: t('connect.disconnectTitle', { name: a.name }), body: t('profitCosts.ads.disconnectBody'), confirmLabel: t('connect.disconnect'), tone: 'danger' }))) return
  await run(`remove:${a.id}`, async () => {
    await call(useApi().DELETE('/profit/ad-accounts/{account}', { params: { ...inWorkspace(), path: { account: a.id } } }))
    if (data.value) data.value = { ...data.value, data: rows.value.filter((x) => x.id !== a.id) }
  }, t('connect.disconnected', { name: a.name }))
}

const open = ref(false)
const again = ref(false)
const form = reactive({ platform: 'meta', external_id: '', name: '', currency: 'EGP', access_token: '', refresh_token: '' })
const problem = ref('')
let once = inWorkspaceOnce()
function start(a: Account | null) {
  Object.assign(form, { platform: a?.platform ?? 'meta', external_id: a?.external_id ?? '', name: a?.name ?? '', currency: a?.currency ?? 'EGP', access_token: '', refresh_token: '' })
  again.value = !!a
  problem.value = ''
  once = inWorkspaceOnce()
  open.value = true
}
watch(open, (v) => { if (!v) form.access_token = form.refresh_token = '' })
async function connect() {
  problem.value = !form.external_id.trim() || !form.name.trim() || form.access_token.trim().length < 8 || !/^[A-Za-z]{3}$/.test(form.currency) ? t('profitCosts.ads.fill') : ''
  if (problem.value) return
  await run('connect', async () => {
    await call(useApi().POST('/profit/ad-accounts', { params: once, body: { platform: form.platform as Account['platform'], external_id: form.external_id.trim(), name: form.name.trim(), currency: form.currency.toUpperCase(), access_token: form.access_token.trim(), refresh_token: form.refresh_token.trim() || null } }))
    open.value = false
    await refresh()
  }, t('connect.connected', { name: form.name }), (e) => { problem.value = e instanceof ApiError && e.status === 422 ? t('profitCosts.ads.refused') : message(e); return true })
}
const problemOf = (a: Account) => (te(`profitCosts.ads.errors.${a.last_error}`) ? t(`profitCosts.ads.errors.${a.last_error}`) : t('connect.problem'))

const importing = ref(false)
const platform = ref('meta')
async function send(file: File, key: string) {
  return (await call(useApi().POST('/profit/ad-spend/import', {
    params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body: { file: file as unknown as string },
    bodySerializer: () => { const d = new FormData(); d.append('file', file, file.name); d.append('platform', platform.value); return d },
  }))).data
}
</script>

<template>
  <SettingsCard id="ads" :title="t('profitCosts.ads.title')" :description="t('profitCosts.ads.sub')">
    <template v-if="canManage && connectable" #actions><UiButton size="sm" variant="secondary" data-new-ads @click="start(null)"><UiIcon name="plus" :size="14" />{{ t('profitCosts.ads.connect') }}</UiButton></template>
    <SettingsTable :caption="t('profitCosts.ads.title')" :columns="columns" :rows="rows" :stack-below="600" :loading="status === 'pending' && !data" :error="!!error" :skeleton-rows="2">
      <template #cell-account="{ row }"><bdi class="font-medium">{{ row.name }}</bdi><span class="block text-caption font-normal text-muted" dir="ltr">{{ row.external_id }}</span></template>
      <template #cell-platform="{ row }">{{ t(`profitCosts.ads.platforms.${row.platform}`) }}</template>
      <template #cell-status="{ row }"><UiChip :tone="row.status === 'active' ? 'ok' : 'bad'">{{ row.status === 'active' ? t('connect.on') : problemOf(row) }}</UiChip></template>
      <template #cell-synced="{ row }">{{ when(row.last_synced_at) || t('stores.notYet') }}</template>
      <template #cell-actions="{ row }">
        <template v-if="canManage">
          <UiButton v-if="connectable && row.status === 'active'" size="sm" variant="secondary" :loading="busy === `sync:${row.id}`" @click="sync(row)">{{ t('stores.syncNow') }}</UiButton>
          <UiButton v-else-if="connectable" size="sm" @click="start(row)">{{ t('profitCosts.ads.again') }}</UiButton>
          <UiButton icon="x" size="sm" variant="ghost" :label="`${t('connect.disconnect')}: ${row.name}`" :loading="busy === `remove:${row.id}`" @click="remove(row)" />
        </template>
        <span v-else />
      </template>
      <template #empty><UiEmptyState compact :title="t('profitCosts.ads.empty')" :body="t(connectable ? 'profitCosts.ads.emptyBody' : 'profitCosts.ads.unavailable')" /></template>
      <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refresh()" /></template>
    </SettingsTable>
    <template #footer><span class="flex flex-wrap items-center justify-between gap-2"><span>{{ t('profitCosts.ads.note') }}</span><UiButton v-if="canManage" size="sm" variant="secondary" @click="importing = true"><UiIcon name="upload" :size="14" />{{ t('profitCosts.ads.csv') }}</UiButton></span></template>
  </SettingsCard>
  <UiModal v-model="open" :title="t(again ? 'profitCosts.ads.again' : 'profitCosts.ads.connect')">
    <form id="ads-form" class="flex flex-col gap-3" novalidate autocomplete="off" @submit.prevent="connect">
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
      <UiSelect v-model="form.platform" :label="t('profitCosts.ads.platform')" :options="PLATFORMS.map((p) => ({ value: p, label: t(`profitCosts.ads.platforms.${p}`) }))" :disabled="again" />
      <div class="grid gap-3 sm:grid-cols-2"><UiInput v-model="form.name" :label="t('connect.label')" maxlength="120" dir="auto" required /><UiInput v-model="form.currency" :label="t('profitCosts.currency')" maxlength="3" dir="ltr" required /></div>
      <UiInput v-model="form.external_id" :label="t('profitCosts.ads.id')" maxlength="64" dir="ltr" required :disabled="again" />
      <UiInput v-model="form.access_token" type="password" autocomplete="off" :label="t('profitCosts.ads.token')" :hint="t('profitCosts.ads.tokenHint')" dir="ltr" required data-private />
      <UiInput v-if="form.platform !== 'meta'" v-model="form.refresh_token" type="password" autocomplete="off" :label="t('profitCosts.ads.refresh')" dir="ltr" data-private />
    </form>
    <template #footer><UiButton variant="secondary" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="ads-form" :loading="busy === 'connect'">{{ t('connect.connect') }}</UiButton></template>
  </UiModal>
  <CsvImportModal v-model="importing" :title="t('profitCosts.ads.csv')" :hint="t('profitCosts.ads.csvHint')" :send="send"><UiSelect v-model="platform" :label="t('profitCosts.ads.platform')" :options="[...PLATFORMS, 'other' as const].map((p) => ({ value: p, label: t(`profitCosts.ads.platforms.${p}`) }))" /></CsvImportModal>
</template>
