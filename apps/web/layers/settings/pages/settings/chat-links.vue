<script setup lang="ts">
import type { components } from '~/types/api'

// Settings › Chat links (#139, #243): tracked wa.me links with their QR codes and numbers, and the website button.
type ChatLink = components['schemas']['ChatLink']

const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
useHead({ title: () => `${t('settingsNav.chatLinks')} · ${t('brand.name')}` })
const canView = computed(() => can('channels.links.view'))
const canManage = computed(() => can('channels.links.manage'))

const route = useRoute()
const tab = ref<'links' | 'button'>(route.query.tab === 'button' ? 'button' : 'links')
const tabs = computed(() => [
  { id: 'links', label: t('chatLinks.tabs.links') },
  { id: 'button', label: t('chatLinks.tabs.button') },
])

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
    if (e instanceof ApiError) error.value = e
    else throw e
  } finally {
    loading.value = false
  }
}
watch([() => session.workspaceId, canView], () => void load(), { immediate: true })

const editing = ref<ChatLink | null>(null)
const formOpen = ref(false)
function start(link: ChatLink | null) {
  editing.value = link
  formOpen.value = true
}
function saved(link: ChatLink) {
  const i = links.value.findIndex((l) => l.id === link.id)
  if (i >= 0) links.value.splice(i, 1, link)
  else links.value.unshift(link)
}

const qrFor = ref<ChatLink | null>(null)
const qrOpen = ref(false)
function showQr(link: ChatLink) {
  qrFor.value = link
  qrOpen.value = true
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
    toast.success(t('chatLinks.deleted'))
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.code === 'chat-link-in-use' ? 'chatLinks.errors.inUse' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}

const sourceLabel = (s: string | null | undefined) => (s ? t(`chatLinks.sources.${s}`) : t('chatLinks.sources.none'))
const revenue = (l: ChatLink) => (l.stats.currency ? formatMoney({ amount: l.stats.delivered_revenue, currency: l.stats.currency }, locale.value) : formatNumber(0, locale.value))
</script>

<template>
  <SettingsFrame>
    <UiCard v-if="permsLoaded && !canView"><UiEmptyState icon="eyeOff" :title="t('chatLinks.denied.title')" :body="t('chatLinks.denied.body')" /></UiCard>
    <template v-else>
      <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <h2 class="flex items-center gap-1 text-h2 font-bold max-md:sr-only">{{ t('chatLinks.title') }}<UiHelp class="max-md:hidden" :title="t('help.chatLinks.title')" :text="t('help.chatLinks.body')" :href="helpUrl('chat-links', locale)" /></h2>
          <p class="text-body text-muted md:mt-1">{{ t('chatLinks.sub') }}<UiHelp class="ms-1 align-middle md:hidden" :title="t('help.chatLinks.title')" :text="t('help.chatLinks.body')" :href="helpUrl('chat-links', locale)" /></p>
        </div>
        <UiButton v-if="canManage && tab === 'links' && links.length" @click="start(null)"><UiIcon name="plus" :size="16" />{{ t('chatLinks.new') }}</UiButton>
      </header>

      <UiTabs id="chat-links" v-model="tab" class="mt-5" :label="t('chatLinks.tabs.label')" :tabs="tabs" />
      <div :id="tabPanelId('chat-links', tab)" role="tabpanel" :aria-labelledby="tabDomId('chat-links', tab)" class="mt-6">
        <template v-if="tab === 'links'">
          <UiErrorState v-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" @retry="load" />
          <UiSkeleton v-else-if="loading && !links.length" class="h-40 w-full !rounded-card" />
          <UiCard v-else-if="!links.length">
            <UiEmptyState variant="first-run" icon="link" :title="t('chatLinks.emptyTitle')" :body="t('chatLinks.emptyBody')" :learn-more-href="helpUrl('chat-links', locale)">
              <UiButton v-if="canManage" @click="start(null)">{{ t('chatLinks.new') }}</UiButton>
            </UiEmptyState>
          </UiCard>
          <ul v-else class="space-y-3">
            <li v-for="link in links" :key="link.id" class="rounded-card border border-line bg-surface p-4 sm:p-5" data-chat-link>
              <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                  <p class="flex flex-wrap items-center gap-2">
                    <span class="truncate text-body font-semibold" dir="auto">{{ link.name }}</span>
                    <UiBadge>{{ sourceLabel(link.source) }}</UiBadge>
                    <UiBadge v-if="!link.active" tone="warning">{{ t('chatLinks.off') }}</UiBadge>
                  </p>
                  <p class="mt-1 truncate text-caption text-muted" dir="ltr">{{ link.url }}</p>
                </div>
                <div class="flex shrink-0 items-center gap-1">
                  <UiButton variant="secondary" size="sm" @click="copy(link)"><UiIcon name="copy" :size="16" />{{ t('chatLinks.copy') }}</UiButton>
                  <UiButton variant="ghost" size="sm" data-qr-button @click="showQr(link)">{{ t('chatLinks.qr') }}</UiButton>
                  <template v-if="canManage">
                    <UiButton variant="ghost" size="sm" :aria-label="t('chatLinks.editOne', { name: link.name })" @click="start(link)">{{ t('chatLinks.edit') }}</UiButton>
                    <UiButton icon="trash" variant="ghost" size="sm" :label="t('chatLinks.deleteOne', { name: link.name })" @click="remove(link)" />
                  </template>
                </div>
              </div>
              <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 sm:grid-cols-5" data-chat-link-stats>
                <div v-for="s in (['clicks', 'visitors', 'conversations', 'orders'] as const)" :key="s">
                  <dt class="text-caption text-muted">{{ t(`chatLinks.stats.${s}`) }}</dt>
                  <dd class="text-body font-semibold tabular-nums">{{ formatNumber(link.stats[s], locale) }}</dd>
                </div>
                <div>
                  <dt class="text-caption text-muted">{{ t('chatLinks.stats.revenue') }}</dt>
                  <dd class="text-body font-semibold tabular-nums">{{ revenue(link) }}</dd>
                </div>
              </dl>
            </li>
          </ul>
          <p v-if="links.length" class="mt-3 text-caption text-muted">{{ t('chatLinks.window', { days: formatNumber(7, locale) }) }}</p>
        </template>
        <WebsiteButtonPanel v-else :links="links" :can-manage="canManage" @new-link="start(null)" />
      </div>

      <ChatLinkFormModal v-model="formOpen" :link="editing" @saved="saved" />
      <ChatLinkQrModal v-model="qrOpen" :link="qrFor" />
    </template>
  </SettingsFrame>
</template>
