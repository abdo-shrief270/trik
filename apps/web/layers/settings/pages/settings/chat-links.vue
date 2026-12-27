<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import type { components } from '~/types/api'

/**
 * S13, chat links (#139, #243): tracked wa.me links with their numbers; one opens in the end panel with its form and
 * QR code. The website button moved to Website chat (S12): the older ?tab=button leads there.
 */
type ChatLink = components['schemas']['ChatLink']

const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can } = usePermissions()
useHead({ title: () => `${t('settingsNav.chatLinks')} · ${t('brand.name')}` })
const canView = computed(() => can('channels.links.view'))
const canManage = computed(() => can('channels.links.manage'))

if (useRoute().query.tab === 'button') void navigateTo('/settings/website-chat#button', { replace: true })

const links = ref<ChatLink[]>([])
const loading = ref(false)
const error = ref<ApiError | null>(null)
async function load() {
  if (!canView.value) return
  const workspace = session.workspaceId
  loading.value = true
  error.value = null
  try {
    const all: ChatLink[] = []
    let cursor: string | undefined
    // up to 500 per workspace: a few pages at most
    do {
      const res = await call(useApi().GET('/chat-links', { params: { ...inWorkspace(), query: { per_page: 100, ...(cursor ? { cursor } : {}) } } }))
      all.push(...(res.data ?? []))
      cursor = res.meta?.next_cursor ?? undefined
    } while (cursor && all.length < 500)
    if (workspace === session.workspaceId) links.value = all
  } catch (e) {
    if (!(e instanceof ApiError)) throw e
    if (!links.value.length) error.value = e
  } finally {
    loading.value = false
  }
}
watch([() => session.workspaceId, canView], () => void load(), { immediate: true })
useLive('chat_links', load, { when: () => canView.value })

const { item: current, panel, dirty, open } = useDirtyPanel<ChatLink>()
async function saved(link: ChatLink) {
  const i = links.value.findIndex((l) => l.id === link.id)
  if (i >= 0) links.value.splice(i, 1, link)
  else links.value.unshift(link)
  await open(link, true)
}

const search = ref('')
const source = ref('all')
const sources = computed(() => [{ value: 'all', label: t('settingsUi.links.anywhere') }, ...[...new Set(links.value.map((l) => l.source ?? ''))].map((s) => ({ value: s, label: sourceLabel(s) }))])
const shown = computed(() => {
  const q = search.value.trim().toLocaleLowerCase()
  return links.value.filter((l) => (source.value === 'all' || (l.source ?? '') === source.value) && (!q || `${l.name} ${l.url}`.toLocaleLowerCase().includes(q)))
})
const totals = computed(() => ({ clicks: shown.value.reduce((n, l) => n + l.stats.clicks, 0), orders: shown.value.reduce((n, l) => n + l.stats.orders, 0) }))
const columns = computed<SettingsColumn[]>(() => [
  { id: 'link', label: t('settingsUi.links.link'), primary: true },
  { id: 'source', phone: 'chip', label: t('settingsUi.links.where') },
  ...(['clicks', 'visitors', 'conversations', 'orders'] as const).map((s) => ({ id: s, label: t(`chatLinks.stats.${s}`), numeric: true })),
  { id: 'revenue', phone: 'line', phoneLabel: true, label: t('chatLinks.stats.revenue'), numeric: true },
  { id: 'on', phone: 'end', label: t('settingsUi.social.onHead') },
  { id: 'copy', label: t('chatLinks.copy'), hideLabel: true, align: 'end', class: 'w-px' },
])
const saving = ref<string | null>(null)
async function toggle(link: ChatLink, active: boolean) {
  saving.value = link.id
  try {
    const res = await call(useApi().PATCH('/chat-links/{link}', { params: { ...inWorkspace(), path: { link: link.id } }, body: { active } }))
    links.value = links.value.map((l) => (l.id === link.id ? res.data : l))
    toast.success(t('chatLinks.saved'))
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.code === 'chat-link-in-use' ? 'chatLinks.errors.inUse' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    saving.value = null
  }
}

async function copy(link: ChatLink) {
  try {
    await navigator.clipboard.writeText(link.url)
    toast.success(t('chatLinks.copied'))
  } catch {
    toast.error(t('chatLinks.copyFailed'))
  }
}

async function remove(link: ChatLink) {
  if (!(await confirm({ title: t('chatLinks.deleteTitle', { name: link.name }), body: t('chatLinks.deleteBody'), confirmLabel: t('chatLinks.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/chat-links/{link}', { params: { ...inWorkspace(), path: { link: link.id } } }))
    links.value = links.value.filter((l) => l.id !== link.id)
    await open(undefined, true)
    toast.success(t('chatLinks.deleted'))
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.code === 'chat-link-in-use' ? 'chatLinks.errors.inUse' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}

const sourceLabel = (s: string | null | undefined) => (s ? t(`chatLinks.sources.${s}`) : t('chatLinks.sources.none'))
const revenue = (l: ChatLink) => (l.stats.currency ? formatMoney({ amount: l.stats.delivered_revenue, currency: l.stats.currency }, locale.value) : formatNumber(0, locale.value))
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('settingsUi.links.sub')" wide panel permission="channels.links.view" :aside-label="t('settingsUi.links.link')">
    <template v-if="canManage" #actions><UiButton data-new-link @click="open(null)"><UiIcon name="plus" :size="16" />{{ t('chatLinks.new') }}</UiButton></template>
    <UiErrorState v-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" @retry="load" />
    <UiEmptyState v-else-if="!loading && !links.length" variant="first-run" icon="link" :title="t('chatLinks.emptyTitle')" :body="t('chatLinks.emptyBody')" :learn-more-href="helpUrl('chat-links', locale)">
      <UiButton v-if="canManage" @click="open(null)">{{ t('chatLinks.new') }}</UiButton>
    </UiEmptyState>
    <template v-else>
      <div class="flex flex-wrap items-center gap-2.5">
        <UiSearchField v-model="search" class="w-full md:w-72" :label="t('settingsUi.links.search')" :placeholder="t('settingsUi.links.search')" />
        <UiSelect v-model="source" class="w-full md:w-44" :label="t('settingsUi.links.where')" hide-label :options="sources" />
        <p v-if="links.length" class="text-caption text-muted md:ms-auto">{{ t('settingsUi.links.totals', { links: formatNumber(shown.length, locale), clicks: formatNumber(totals.clicks, locale), orders: formatNumber(totals.orders, locale) }) }}</p>
      </div>
      <SettingsTable card :caption="t('chatLinks.title')" :columns="columns" :rows="shown" :stack-below="700" clickable :current="current?.id" :loading="loading && !links.length" :skeleton-rows="4" @row-click="open($event)">
        <template #cell-link="{ row }"><button type="button" class="relative block text-start font-medium hit-44 hover:text-indigo" data-chat-link @click="open(row)"><bdi>{{ row.name }}</bdi></button><span class="block text-caption font-normal text-muted" dir="ltr">{{ row.url.replace(/^https?:\/\//, '') }}</span></template>
        <template #cell-source="{ row }"><UiChip>{{ sourceLabel(row.source) }}</UiChip></template>
        <template v-for="s in (['clicks', 'visitors', 'conversations', 'orders'] as const)" :key="s" #[`cell-${s}`]="{ row }">{{ formatNumber(row.stats[s], locale) }}</template>
        <template #cell-revenue="{ row }"><bdi>{{ revenue(row) }}</bdi></template>
        <template #cell-on="{ row }"><UiSwitch :model-value="!!row.active" :label="t('settingsUi.links.onOne', { name: row.name })" hide-label :disabled="!canManage" :loading="saving === row.id" @update:model-value="toggle(row, $event)" /></template>
        <template #cell-copy="{ row }"><UiButton icon="copy" size="sm" variant="ghost" :label="`${t('chatLinks.copy')}: ${row.name}`" @click="copy(row)" /></template>
        <template #empty><UiEmptyState variant="filtered" compact :title="t('settingsUi.links.noMatch')"><UiButton size="sm" variant="secondary" @click="search = ''; source = 'all'">{{ t('ui.filters.clear') }}</UiButton></UiEmptyState></template>
      </SettingsTable>
      <p class="text-caption text-muted">{{ t('chatLinks.window', { days: formatNumber(7, locale) }) }}</p>
      <UiAlert tone="info">{{ t('settingsUi.links.button') }}<template #action><UiButton size="sm" variant="secondary" to="/settings/website-chat">{{ t('settingsUi.links.setUp') }}</UiButton></template></UiAlert>
    </template>
    <template v-if="current !== undefined" #aside><ChatLinkPanel :key="current?.id ?? 'new'" :link="current" :may-edit="canManage" @close="open(undefined)" @saved="saved" @remove="remove" @dirty="dirty = $event" /></template>
  </SettingsFrame>
</template>
