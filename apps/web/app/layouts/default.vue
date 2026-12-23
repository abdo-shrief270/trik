<script setup lang="ts">
/**
 * The app shell. From `md`: the icon rail (AppRail) beside the page. Below `md`: the page and a bottom tab bar
 * whose "More" opens a sheet with the rest. Notices sit in one region above the page (AppBanners). The viewport
 * has a fixed height: pages scroll inside <main>.
 *
 * A page built on UiFrame brings its side panel (with the workspace switcher this layout hands it), its top bar
 * and its end panel. A page that is not yet gets the workspace in the rail and, on a phone, the workspace top bar.
 * The command bar (Ctrl+K) and the keyboard-shortcuts sheet are mounted here, once.
 */
import { WorkspaceSwitcher } from '#components'

const session = useSessionStore()
const { t } = useI18n()
const route = useRoute()
const toast = useToast()

// A page of a feature that is off in this workspace (#32): say so instead of showing a screen whose every request
// answers 404. Only once the list has loaded; settings sections say it inside their own frame.
const { enabled, view: featureViewOf, detail: featureDetail, loaded: featuresLoaded } = useFeatures()
const pageFeature = computed(() => featureForPath(route.path))
// How the page's feature shows for this seller (M9): `on`, or why not (hidden, locked, coming soon).
const pageView = computed(() => (pageFeature.value && featuresLoaded.value ? featureViewOf(pageFeature.value) : 'on'))
// Turned off while the page was open (Trik stopped it, or the plan changed): say so until the next page change.
// Another workspace has its own features: there nothing was turned off, so the page starts over.
const viewAtOpen = ref<ReturnType<typeof featureViewOf> | null>(null)
watch(() => [route.path, featuresLoaded.value, session.workspaceId] as const, ([path, loaded, workspace], before) => {
  if (before && before[2] !== workspace) viewAtOpen.value = null
  if (!loaded) return
  if (!before || before[0] !== path || viewAtOpen.value === null) viewAtOpen.value = pageView.value
}, { immediate: true })
const turnedOff = computed(() => turnedOffInUse(viewAtOpen.value, pageView.value))
const canUpgrade = computed(() => can('billing.subscription.manage') && enabled('billing'))

// UiFrame asks the layout for the head of its side panel, and tells it when a frame (with a side panel) is here.
const frames = ref(0)
const sides = ref(0)
provide(UI_FRAME_HOST, { sideHead: WorkspaceSwitcher, frames, sides })
const desk = useMediaQuery(FRAME_QUERY.desk)
const workspaceInRail = computed(() => sides.value === 0 || !desk.value)

// Ctrl / Cmd + K opens the command bar from any page and any focus.
const command = useCommandBar()
function onCommandKey(e: KeyboardEvent) {
  if (!isCommandKey(e) || e.defaultPrevented) return
  e.preventDefault()
  command.open.value = !command.open.value
}
onMounted(() => window.addEventListener('keydown', onCommandKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onCommandKey))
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
  if (!main.value) return
  main.value.scrollTop = 0 // <main> outlives the page: the new one starts at its top, not where the last was scrolled to
  main.value.focus({ preventScroll: true })
})
// The page fades in and rises 6 px; the rail, the tabs and the notices stay still.
usePageMotion(main, () => route.path)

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
  <div class="relative flex h-dvh flex-col overflow-hidden bg-surface max-md:[--ui-toast-offset:3.5rem] md:flex-row md:[--ui-toast-inset:var(--trik-layout-rail)]">
    <!-- relative (above): absolutely positioned bits inside a page (sr-only text in a wide table) are clipped here, not by the document -->
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-toast focus:rounded-control focus:bg-indigo focus:px-4 focus:py-2 focus:text-white">{{ t('shell.skip') }}</a>

    <AppTopBar v-if="frames === 0" class="md:hidden" />
    <AppRail class="max-md:hidden" :show-workspace="workspaceInRail" />

    <div class="flex min-h-0 min-w-0 flex-1 flex-col">
      <AppBanners />
      <!-- [&>*]:min-w-0: a page is never wider than the space beside the rail (wide content scrolls inside the page) -->
      <main id="main" ref="main" tabindex="-1" class="flex min-h-0 flex-1 overflow-y-auto outline-none [&>*]:min-w-0">
        <!-- A page of a feature that is not on here is never an error page: it says what is true and what to do. -->
        <UiPage v-if="turnedOff" width="form">
          <UiAlert tone="warning" :title="t('shell.feature.turnedOff.title')" live="polite">
            {{ t('shell.feature.turnedOff.body') }}
            <template #action><UiButton to="/" variant="secondary" size="sm">{{ t('shell.featureOff.home') }}</UiButton></template>
          </UiAlert>
        </UiPage>
        <UiPage v-else-if="pageView === 'locked'" width="form">
          <UiCard>
            <UiProblemState kind="locked" :title="featureDetail(pageFeature!)?.plan ? t('shell.feature.locked.titlePlan', { plan: featureDetail(pageFeature!)!.plan }) : undefined" :body="canUpgrade ? t('shell.feature.locked.bodyOwner') : t('shell.feature.locked.bodyMember')">
              <UiButton v-if="canUpgrade" to="/settings/billing" size="sm">{{ t('shell.feature.locked.upgrade') }}</UiButton>
              <UiButton to="/" variant="secondary" size="sm">{{ t('shell.featureOff.home') }}</UiButton>
            </UiProblemState>
          </UiCard>
        </UiPage>
        <UiPage v-else-if="pageView === 'coming_soon'" width="form">
          <UiCard>
            <UiProblemState kind="soon"><UiButton to="/" variant="secondary" size="sm">{{ t('shell.featureOff.home') }}</UiButton></UiProblemState>
          </UiCard>
        </UiPage>
        <UiPage v-else-if="pageView === 'hidden'" width="form">
          <UiCard>
            <UiProblemState kind="feature-off" :title="t('shell.featureOff.title')" :body="t('shell.featureOff.body')">
              <UiButton to="/support" variant="secondary" size="sm">{{ t('ui.error.support') }}</UiButton>
              <UiButton to="/" variant="ghost" size="sm">{{ t('shell.featureOff.home') }}</UiButton>
            </UiProblemState>
          </UiCard>
        </UiPage>
        <slot v-else />
      </main>
    </div>

    <AppTabBar v-model:more="more" class="md:hidden" />
    <AppMoreSheet v-model="more" />
    <ShortcutsSheet />
    <AppCommandBar />
    <UiToaster />
  </div>
</template>
