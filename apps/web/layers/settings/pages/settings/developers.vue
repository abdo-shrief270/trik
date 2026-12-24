<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import { firstAndMore, hostOf, usageTable, type ApiKey, type Webhook } from '../../utils/developers'

/**
 * S28, developers (#275, #276): API keys, webhook endpoints with their delivery log, and requests per key and month.
 * A key and a signing secret are shown once, in SettingsSecret, and never stored by the page.
 */
const { t, te, locale } = useI18n()
const session = useSessionStore()
const confirm = useConfirm()
const when = useWhen()
const { can } = usePermissions()
useHead({ title: () => `${t('settingsNav.developers')} · ${t('brand.name')}` })
const ready = computed(() => can('developer.api.manage'))
const revoked = ref(false)
function load<T>(name: string, read: () => Promise<T>) {
  return useAsyncData(() => `developer-${name}:${session.workspaceId}:${ready.value}`, async () => (ready.value ? await read() : null), { watch: [() => session.workspaceId, ready] })
}
const keys = load('keys', async () => (await call(useApi().GET('/developer/keys', { params: { ...inWorkspace(), query: revoked.value ? { include_revoked: 1 as never } : {} } }))).data)
const hooks = load('webhooks', async () => (await call(useApi().GET('/developer/webhooks', { params: inWorkspace() }))).data)
const catalog = load('catalog', async () => (await call(useApi().GET('/developer/catalog', { params: inWorkspace() }))).data)
const usage = load('usage', async () => (await call(useApi().GET('/developer/usage', { params: inWorkspace() }))).data)
watch(revoked, () => void keys.refresh())
const problem = computed(() => { const e: unknown = keys.error.value?.cause ?? keys.error.value; return e instanceof ApiError ? e : null })

type Picked = { kind: 'key'; key: ApiKey | null } | { kind: 'hook'; hook: Webhook | null }
const { item, panel, dirty, open } = useDirtyPanel<Picked>()
const secret = reactive<{ value: string | null; title: string; label: string; note: string }>({ value: null, title: '', label: '', note: '' })
const reveal = (kind: 'key' | 'hook', value: string | undefined) => { if (value) Object.assign(secret, { value, title: t(`developers.reveal.${kind}`), label: t(kind === 'key' ? 'developers.key' : 'connect.secret'), note: t(`developers.reveal.${kind}Note`) }) }
const { busy, run, message } = useSettingsAction()

async function keySaved(k: ApiKey) {
  reveal('key', k.key)
  await keys.refresh()
  const saved = keys.data.value?.find((x) => x.id === k.id)
  await open(saved ? { kind: 'key', key: saved } : undefined, true)
}
async function replaceKey(k: ApiKey) {
  if (!(await confirm({ title: t('developers.replaceTitle', { name: k.name }), body: t('developers.replaceBody'), confirmLabel: t('developers.replace') }))) return
  await run(`replace:${k.id}`, async () => keySaved((await call(useApi().POST('/developer/keys/{key}/rotate', { params: { ...inWorkspace(), path: { key: k.id } } }))).data), t('developers.replaced'), (e) => (e instanceof ApiError && te(`developers.errors.${e.code}`) ? t(`developers.errors.${e.code}`) : message(e)))
}
async function revokeKey(k: ApiKey) {
  if (!(await confirm({ title: t('developers.revokeTitle', { name: k.name }), body: t('developers.revokeBody'), confirmLabel: t('developers.revoke'), tone: 'danger' }))) return
  await run(`revoke:${k.id}`, async () => {
    await call(useApi().DELETE('/developer/keys/{key}', { params: { ...inWorkspace(), path: { key: k.id } } }))
    await open(undefined, true)
    await Promise.all([keys.refresh(), hooks.refresh()])
  }, t('developers.revokedDone'))
}
async function hookSaved(w: Webhook) {
  reveal('hook', w.secret)
  await hooks.refresh()
  const saved = hooks.data.value?.find((x) => x.id === w.id)
  await open(saved ? { kind: 'hook', hook: saved } : undefined, true)
}
const toggleHook = (w: Webhook, active: boolean) => run(w.id, async () => {
  const res = await call(useApi().PATCH('/developer/webhooks/{subscription}', { params: { ...inWorkspace(), path: { subscription: w.id } }, body: { active } }))
  hooks.data.value = (hooks.data.value ?? []).map((x) => (x.id === w.id ? res.data : x))
}, t('settingsUi.saved'))
async function removeHook(w: Webhook) {
  if (!(await confirm({ title: t('developers.removeTitle', { host: hostOf(w.url) }), body: t('developers.removeBody'), confirmLabel: t('developers.remove'), tone: 'danger' }))) return
  await run(`remove:${w.id}`, async () => {
    await call(useApi().DELETE('/developer/webhooks/{subscription}', { params: { ...inWorkspace(), path: { subscription: w.id } } }))
    await open(undefined, true)
    await hooks.refresh()
  }, t('developers.removed'))
}

const keyRows = computed(() => keys.data.value ?? [])
const hookRows = computed(() => hooks.data.value ?? [])
const live = computed(() => keyRows.value.filter((k) => k.status !== 'revoked').length)
const num = (n: number) => formatNumber(n, locale.value)
const keyColumns = computed<SettingsColumn[]>(() => [
  { id: 'key', label: t('developers.key'), primary: true }, { id: 'mode', phone: 'chip', label: t('developers.mode') }, { id: 'may', phone: 'foot', label: t('developers.may') }, { id: 'month', phone: 'line', phoneLabel: true, label: t('developers.thisMonth'), numeric: true }, { id: 'used', phoneLabel: true, label: t('developers.lastUsed') }, { id: 'status', phone: 'chip', label: t('settingsUi.status') },
])
const hookColumns = computed<SettingsColumn[]>(() => [{ id: 'url', label: t('developers.endpoint'), primary: true }, { id: 'events', label: t('developers.events') }, { id: 'by', label: t('developers.by') }, { id: 'last', phoneLabel: true, label: t('developers.lastDelivery') }, { id: 'on', phone: 'end', label: t('settingsUi.social.onHead') }])
const KEY_TONE = { active: 'ok', rotating: 'warn', expired: 'mute', revoked: 'mute' } as const
const table = computed(() => usageTable(usage.data.value ?? []))
const monthName = (m: string) => new Intl.DateTimeFormat(intlLocale(locale.value), { month: 'short', timeZone: 'UTC' }).format(new Date(`${m.slice(0, 7)}-15T00:00:00Z`))
const usageColumns = computed<SettingsColumn[]>(() => [{ id: 'name', label: t('developers.key'), primary: true }, ...table.value.months.map((m) => ({ id: m, label: monthName(m), numeric: true }))])
const sections = computed(() => [{ id: 'keys', label: t('developers.keys'), count: keyRows.value.length || null }, { id: 'webhooks', label: t('developers.webhooks'), count: hookRows.value.length || null }, { id: 'usage', label: t('developers.usage') }])
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('developers.sub')" wide panel feature="developer_api" permission="developer.api.manage" :aside-label="t('settingsNav.developers')">
    <template #tabs><SettingsJump :label="t('settingsNav.developers')" :sections="sections" /></template>
    <SettingsCard id="keys" :title="t('developers.keys')" :description="t('developers.keysSub')">
      <template #actions>
        <a :href="helpUrl('developer-api', locale)" target="_blank" rel="noopener" class="inline-flex items-center gap-1 text-indigo hover:underline">{{ t('developers.reference') }}<UiIcon name="externalLink" :size="12" /><span class="sr-only">{{ t('ui.newTab') }}</span></a>
        <UiButton size="sm" variant="secondary" data-new-key @click="open({ kind: 'key', key: null })"><UiIcon name="plus" :size="14" />{{ t('developers.newKey') }}</UiButton>
      </template>
      <SettingsTable :caption="t('developers.keys')" :columns="keyColumns" :rows="keyRows" :stack-below="640" clickable :current="item?.kind === 'key' ? item.key?.id : undefined" :loading="keys.status.value === 'pending' && !keys.data.value" :error="!!keys.error.value" :skeleton-rows="3" @row-click="open({ kind: 'key', key: $event })">
        <template #cell-key="{ row }"><button type="button" class="relative block text-start font-medium hit-44 hover:text-indigo" data-key @click="open({ kind: 'key', key: row })"><bdi>{{ row.name }}</bdi></button><code class="block text-caption font-normal text-muted" dir="ltr">{{ row.prefix }}…</code></template>
        <template #cell-mode="{ row }"><UiChip :tone="row.mode === 'live' ? 'ok' : 'mute'">{{ t(`developers.modes.${row.mode}`) }}</UiChip></template>
        <template #cell-may="{ row }"><UiChip><bdi dir="ltr">{{ firstAndMore(row.scopes).first }}</bdi></UiChip><span v-if="firstAndMore(row.scopes).more" class="ms-1.5 text-caption text-muted" dir="ltr">+{{ num(firstAndMore(row.scopes).more) }}</span></template>
        <template #cell-month="{ row }">{{ row.monthly_quota ? t('discounts.of', { n: num(row.requests_this_month ?? 0), all: num(row.monthly_quota) }) : num(row.requests_this_month ?? 0) }}</template>
        <template #cell-used="{ row }">{{ row.last_used_at ? when(row.last_used_at) : t('quickPage.never') }}</template>
        <template #cell-status="{ row }"><UiChip :tone="KEY_TONE[row.status]">{{ t(`developers.status.${row.status}`) }}</UiChip></template>
        <template #empty><UiEmptyState compact icon="lock" :title="t('developers.noKeys')" :body="t('developers.noKeysBody')"><UiButton size="sm" @click="open({ kind: 'key', key: null })">{{ t('developers.newKey') }}</UiButton></UiEmptyState></template>
        <template #error><UiErrorState compact :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" :request-id="problem?.problem.requestId" @retry="keys.refresh()" /></template>
      </SettingsTable>
      <template #footer><span class="flex flex-wrap items-center justify-between gap-2"><span>{{ t('developers.keysNote', { n: num(live) }, live) }}</span><button type="button" class="relative text-indigo hit-44 hover:underline" @click="revoked = !revoked">{{ t(revoked ? 'developers.hideRevoked' : 'developers.showRevoked') }}</button></span></template>
    </SettingsCard>

    <SettingsCard id="webhooks" :title="t('developers.webhooks')" :description="t('developers.webhooksSub')">
      <template #actions><UiButton size="sm" variant="secondary" data-new-hook :disabled="hookRows.length >= 20" @click="open({ kind: 'hook', hook: null })"><UiIcon name="plus" :size="14" />{{ t('developers.newHook') }}</UiButton></template>
      <SettingsTable :caption="t('developers.webhooks')" :columns="hookColumns" :rows="hookRows" :stack-below="640" clickable :current="item?.kind === 'hook' ? item.hook?.id : undefined" :loading="hooks.status.value === 'pending' && !hooks.data.value" :error="!!hooks.error.value" :skeleton-rows="2" @row-click="open({ kind: 'hook', hook: $event })">
        <template #cell-url="{ row }"><button type="button" class="relative block max-w-full text-start font-medium break-all hit-44 hover:text-indigo" dir="ltr" data-hook @click="open({ kind: 'hook', hook: row })">{{ row.url }}</button><span class="block text-caption font-normal text-muted"><bdi>{{ row.disabled_reason === 'failing' ? t('developers.stopped') : row.description }}</bdi></span></template>
        <template #cell-events="{ row }"><UiChip><bdi dir="ltr">{{ firstAndMore(row.events).first }}</bdi></UiChip><span v-if="firstAndMore(row.events).more" class="ms-1.5 text-caption text-muted" dir="ltr">+{{ num(firstAndMore(row.events).more) }}</span></template>
        <template #cell-by="{ row }">{{ t(row.source === 'hook' ? 'developers.byKey' : 'developers.byTeam') }}</template>
        <template #cell-last="{ row }"><template v-if="row.last_delivery_at"><span :class="row.consecutive_failures ? 'text-danger' : 'text-success'">{{ t(row.consecutive_failures ? 'developers.delivery.failed' : 'developers.delivery.delivered') }}</span><span class="block text-caption text-muted">{{ when(row.last_delivery_at) }}</span></template><template v-else>{{ t('quickPage.never') }}</template></template>
        <template #cell-on="{ row }"><UiSwitch :model-value="row.active" :label="t('developers.hookOn', { host: hostOf(row.url) })" hide-label :loading="busy === row.id" @update:model-value="toggleHook(row, $event)" /></template>
        <template #empty><UiEmptyState compact icon="link" :title="t('developers.noHooks')" :body="t('developers.noHooksBody')" /></template>
        <template #error><UiErrorState compact :message="t('errors.generic')" @retry="hooks.refresh()" /></template>
      </SettingsTable>
      <template #footer>{{ t('developers.hooksNote', { n: num(hookRows.length), max: 20 }) }}</template>
    </SettingsCard>

    <SettingsCard id="usage" :title="t('developers.usage')">
      <SettingsTable :caption="t('developers.usage')" :columns="usageColumns" :rows="table.keys" :loading="usage.status.value === 'pending' && !usage.data.value" :error="!!usage.error.value" :skeleton-rows="2">
        <template #cell-name="{ row }"><bdi class="font-medium">{{ row.name }}</bdi></template>
        <template v-for="m in table.months" :key="m" #[`cell-${m}`]="{ row }">{{ row.counts[m] === undefined ? '—' : num(row.counts[m]!) }}</template>
        <template #empty><UiEmptyState compact :title="t('developers.noUsage')" /></template>
        <template #error><UiErrorState compact :message="t('errors.generic')" @retry="usage.refresh()" /></template>
      </SettingsTable>
      <template #footer>{{ t('developers.usageNote') }}</template>
    </SettingsCard>
    <SettingsSecret v-model="secret.value" :title="secret.title" :label="secret.label" :note="secret.note" />
    <template v-if="item" #aside>
      <ApiKeyPanel v-if="item.kind === 'key'" :key="item.key?.id ?? 'new'" :api-key="item.key" :scopes="catalog.data.value?.scopes ?? []" @close="open(undefined)" @saved="keySaved" @replace="replaceKey" @revoke="revokeKey" @dirty="dirty = $event" />
      <WebhookPanel v-else :key="item.hook?.id ?? 'new'" :webhook="item.hook" :events="catalog.data.value?.events ?? []" @close="open(undefined)" @saved="hookSaved" @secret="reveal('hook', $event)" @remove="removeHook" @dirty="dirty = $event" />
    </template>
  </SettingsFrame>
</template>
