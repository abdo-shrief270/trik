<script setup lang="ts">
/**
 * The app shell. From `md`: a labelled rail (AppRail) beside the page. Below `md`: a slim top bar with the
 * workspace, the page, and a bottom tab bar whose "More" opens a sheet with the rest. Notices sit in one region
 * above the page (AppBanners). The viewport has a fixed height: pages scroll inside <main>.
 */
const session = useSessionStore()
const { t } = useI18n()
const route = useRoute()
const toast = useToast()

// A page of a feature that is off in this workspace (#32): say so instead of showing a screen whose every request
// answers 404. Only once the list has loaded; settings sections say it inside their own frame.
const { enabled, loaded: featuresLoaded } = useFeatures()
const featureOff = computed(() => {
  const feature = featureForPath(route.path)
  return !!feature && featuresLoaded.value && !enabled(feature)
})
const more = ref(false)
const main = ref<HTMLElement | null>(null)

// `?` lists the keyboard shortcuts (the board and the inbox bind theirs).
const shortcuts = useShortcutsSheet()
useShortcuts({ '?': () => (shortcuts.value = true) })

// Ctrl / Cmd + 1…9 switches workspace, in the order the switcher lists them (#369). Not while typing in a field,
// and not inside a dialog. In a browser tab the browser may keep these keys for its own tabs; the installed app gets them.
function onWorkspaceKey(e: KeyboardEvent) {
  const index = workspaceShortcut(e)
  if (index === null || e.defaultPrevented) return
  if (isTypingTarget(e.target as HTMLElement | null) || document.querySelector('dialog[open]')) return
  const target = switcherOrder(session.organizations, session.workspaces)[index]
  if (!target?.id) return
  e.preventDefault()
  if (target.id === session.workspaceId) return
  session.selectWorkspace(target.id)
  refreshNuxtData()
  toast.success(t('shell.switched', { workspace: target.name ?? '' }))
}
onMounted(() => window.addEventListener('keydown', onWorkspaceKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onWorkspaceKey))

// A new page: keyboard and screen-reader users continue from the top of its content, not from the link they used.
// (Only the path: a query change, like opening a chat in the inbox, keeps focus where it is.)
watch(() => route.path, async () => {
  await nextTick()
  main.value?.focus({ preventScroll: true })
})

// Badges arrive live (badges.updated on user:{id}); poll only while live updates aren't flowing.
onRealtime((e) => {
  if (e.type === 'badges.updated') session.setBadges(e.workspace_id, { unread: e.unread, assigned_to_me: e.assigned_to_me })
  if (e.type === 'resync') session.load().catch(() => {})
  // A customer answered a review request with "bad" (#114): tell the team now, and mark their conversation in the
  // inbox (the conversation is open and unread already).
  if (e.type === 'review.unhappy') {
    if (e.contact_id && !unhappy.value.includes(e.contact_id)) unhappy.value = [...unhappy.value, e.contact_id]
    toast.error(t('ops.review.unhappyToast'), { action: { label: t('ops.review.openOrder'), onClick: () => void navigateTo(`/orders/${e.order_id}`) } })
  }
})
const unhappy = useUnhappyReviews()

// Inbox tools: a note mentions this person (the bell's count, and a toast with "Open"); a conversation they snoozed
// is back. Both arrive on the person's own channel for every workspace: only the open one speaks up.
const { can, loaded: permsLoaded } = usePermissions()
const { count: mentions, refresh: refreshMentions } = useMentionCount()
const mentionsOn = computed(() => permsLoaded.value && can('inbox.conversations.view') && enabled('inbox'))
watch([mentionsOn, () => session.workspaceId], ([on]) => (on ? void refreshMentions() : (mentions.value = 0)), { immediate: true })
const mentionsSoon = settle(() => mentionsOn.value && refreshMentions())
onRealtime((e) => {
  if (e.type === 'resync') mentionsSoon()
  if (e.type === 'mention.created' && e.workspace_id === session.workspaceId) {
    mentionsSoon()
    toast.info(t('inbox.mentions.toast'), { action: { label: t('inbox.mentions.open'), onClick: () => void navigateTo({ path: '/inbox', query: { c: e.conversation_id } }) } })
  }
  if (e.type === 'conversation.snooze_ended' && e.workspace_id === session.workspaceId) {
    toast.info(t('inbox.snooze.endedToast'), { action: { label: t('inbox.mentions.open'), onClick: () => void navigateTo({ path: '/inbox', query: { c: e.conversation_id } }) } })
  }
})
// The person's own status (#86): a heartbeat about once a minute while the app is visible keeps an online agent
// online. Only for someone who answers conversations, where the inbox is on.
const presenceOn = computed(() => permsLoaded.value && can('inbox.conversations.reply') && enabled('inbox') && !session.suspended)
const agentStatus = useAgentStatus()
useAgentPresence(presenceOn, () => {
  toast.info(t('agentStatus.autoOffline'), { action: { label: t('agentStatus.goOnline'), onClick: () => void agentStatus.set('online').catch(() => {}) } })
})

let timer: ReturnType<typeof setInterval> | undefined
function poll() {
  if (document.visibilityState !== 'visible' || realtimeConnected.value) return
  session.load().catch(() => {})
  if (mentionsOn.value) void refreshMentions()
}
onMounted(() => (timer = setInterval(poll, 60_000)))
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="relative flex h-dvh flex-col overflow-hidden max-md:[--ui-toast-offset:4rem] md:flex-row">
    <!-- relative (above): absolutely positioned bits inside a page (sr-only text in a wide table) are clipped here, not by the document -->
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-toast focus:rounded-control focus:bg-indigo focus:px-4 focus:py-2 focus:text-white">{{ t('shell.skip') }}</a>

    <AppTopBar class="md:hidden" />
    <AppRail class="max-md:hidden" />

    <div class="flex min-h-0 min-w-0 flex-1 flex-col">
      <AppBanners />
      <!-- [&>*]:min-w-0: a page is never wider than the space beside the rail (wide content scrolls inside the page) -->
      <main id="main" ref="main" tabindex="-1" class="flex min-h-0 flex-1 overflow-y-auto outline-none [&>*]:min-w-0">
        <UiPage v-if="featureOff" width="form">
          <UiCard><UiEmptyState icon="info" :title="t('shell.featureOff.title')" :body="t('shell.featureOff.body')"><UiButton to="/" variant="secondary" size="sm">{{ t('shell.featureOff.home') }}</UiButton></UiEmptyState></UiCard>
        </UiPage>
        <slot v-else />
      </main>
    </div>

    <AppTabBar v-model:more="more" class="md:hidden" />
    <AppMoreSheet v-model="more" />
    <ShortcutsSheet />
    <UiToaster />
  </div>
</template>
