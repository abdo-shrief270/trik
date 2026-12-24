<script setup lang="ts">
import type { FilterChip } from '../../ui/components/UiFilterChips.vue'
import type { NotificationsFeed } from '../composables/useNotifications'
import { dayHeading, notifyDays, notifyRoute, NOTIFY_KEEP_DAYS, type ApiNotification, type NotifyKind, type NotifyTab } from '../utils/notifications'

/**
 * The notifications list (W64, and X5 on a phone): the header, the tabs with their unread counts, the rows under
 * their days, and the footer. It is the content only: NotificationsDrawer hosts it beside the rail, the
 * /notifications page hosts it on UiFrame.
 *
 *   <NotificationsPanel compact initial-kind="mention" @navigate="open = false" />
 *
 * - `compact`: inside a panel of fixed height (the list scrolls, the footer has "See all").
 * - `heading: false` with `feed`: the host draws the title and the actions itself, on the same state
 *   (`const feed = useNotifications()`), as the page does in UiFrame's top bar.
 * - `navigate` fires when a row, a row's button or a link of the panel was chosen, so the host can close.
 *
 * Where notifications are not turned on, it is today's mentions list (no tabs); a row is a link only where the person
 * may open what it points at.
 */
const props = withDefaults(defineProps<{ initialKind?: NotifyKind; compact?: boolean; heading?: boolean; feed?: NotificationsFeed }>(), {
  initialKind: undefined, compact: false, heading: true, feed: undefined,
})
const emit = defineEmits<{ navigate: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()
const { timeZone } = useWorkspaceSettings()
const feed = props.feed ?? useNotifications(props.initialKind)
const { tabs, tab, counts, notificationsOn, ready } = feed
const current = computed(() => feed.feed.value)
const titleId = useId()

const chips = computed<FilterChip[]>(() => tabs.value.map((id) => ({ id, label: t(`notify.tabs.${id}`), ...(counts.value[id] ? { count: counts.value[id] } : {}) })))
const picked = computed({ get: () => tab.value as string, set: (v) => { tab.value = v as NotifyTab } })
/** With one list only (mentions, where notifications are not on) the title says which. */
const title = computed(() => (notificationsOn.value || !tabs.value.length ? t('notify.title') : t('notify.tabs.mention')))

const days = computed(() => notifyDays(current.value.items, timeZone.value))
const waiting = useDelayedLoading(() => (current.value.loading && !current.value.loaded) || (!tabs.value.length && !ready.value))
/** The API said no (the feature was turned off a moment ago, or is not there): not an error to retry. */
const refused = computed(() => !!current.value.error && [403, 404].includes(current.value.error.status))
const { view } = useFeatures()
const access = computed(() => ({ ...feed.access, rescues: view('couriers') === 'on' && feed.access.can('orders.orders.view') }))
const target = (n: ApiNotification) => notifyRoute(n, access.value)

// news never moves a row under the pointer or the keyboard: it waits until both have left the list
const pointer = ref(false)
const focus = ref(false)
watch([pointer, focus], ([p, f]) => {
  feed.hold(p || f)
  if (!p && !f) feed.showIncoming()
})
onBeforeUnmount(() => feed.hold(false))

// one stable sentence per change, for screen readers
const said = ref('')
const marking = ref(false)
async function readAll() {
  marking.value = true
  try {
    await feed.markAllRead()
    said.value = t('notify.allReadDone')
  } catch {
    toast.error(t('notify.readFailed'))
  } finally {
    marking.value = false
  }
}
function read(n: ApiNotification) {
  feed.markRead([n]).catch(() => toast.error(t('notify.readFailed')))
}
/** "Confirm" on a paid deposit: the order is confirmed from here, and the row is read. A refusal says why, and the row stays. */
const confirming = ref<string | null>(null)
async function confirmOrder(n: ApiNotification, order: string) {
  if (confirming.value) return
  confirming.value = n.id
  try {
    const res = await call(useApi().POST('/orders/{order}/confirm', { params: { ...inWorkspace(), path: { order } } }))
    toast.success(t('order.confirmedDone', { n: orderNo(res.data?.number) }))
    read(n)
  } catch (e) {
    const code = e instanceof ApiError ? `inbox.errors.${e.code}` : ''
    toast.error(code && te(code) ? t(code) : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    confirming.value = null
  }
}
/** A row or its button was chosen: it is read, and the host may close (the link itself navigates). */
function open(n: ApiNotification) {
  feed.markRead([n]).catch(() => {})
  emit('navigate')
}
</script>

<template>
  <section class="flex min-w-0 flex-col" :class="compact ? 'h-full min-h-0' : ''" :aria-labelledby="heading ? titleId : undefined" :aria-label="heading ? undefined : title" data-notifications>
    <header v-if="heading" class="flex shrink-0 items-center gap-2 px-3.5 pt-3 pb-2">
      <h2 :id="titleId" class="min-w-0 flex-1 truncate text-h2 font-semibold">{{ title }}</h2>
      <UiButton v-if="tabs.length" variant="ghost" size="sm" class="!text-indigo" :disabled="!counts.all" :loading="marking" data-notify-read-all @click="readAll">{{ t('notify.readAll') }}</UiButton>
      <NuxtLink to="/settings/profile" class="relative grid size-7 shrink-0 place-items-center rounded-control text-muted hit-44 hover:bg-surface-hover hover:text-ink" :aria-label="t('notify.settings')" :title="t('notify.settings')" @click="emit('navigate')">
        <UiIcon name="settings" :size="16" />
      </NuxtLink>
    </header>
    <div v-if="tabs.length > 1" class="shrink-0 border-b border-line px-3.5 pb-2.5" :class="heading ? '' : 'pt-2.5'">
      <UiFilterChips v-model="picked" :label="t('notify.show')" :chips="chips" />
    </div>
    <div v-else-if="heading" class="shrink-0 border-b border-line" />
    <p class="sr-only" role="status">{{ said }}</p>

    <!-- relative: the rows' sr-only text scrolls with the list -->
    <div class="relative min-h-0 flex-1" :class="compact ? 'overflow-y-auto' : ''" :aria-busy="current.loading || undefined">
      <template v-if="!tabs.length">
        <UiSkeletonRows v-if="!ready" v-show="waiting" shape="list" :rows="5" />
        <UiProblemState v-else-if="session.suspended" kind="suspended" compact />
        <UiProblemState v-else kind="feature-off" compact :title="t('notify.off.title')" :body="t('notify.off.body')" />
      </template>
      <UiProblemState v-else-if="refused && !current.items.length" kind="feature-off" compact :title="t('notify.off.title')" :body="t('notify.off.body')" />
      <UiErrorState
        v-else-if="current.error && !current.items.length"
        compact
        :message="t(problemMessageKey(current.error.problem))"
        :request-id="current.error.problem.requestId"
        :retrying="current.loading"
        @retry="feed.load()"
      />
      <UiSkeletonRows v-else-if="!current.loaded" v-show="waiting" shape="list" :rows="6" />
      <UiEmptyState v-else-if="!current.items.length && !current.incoming.length" compact icon="bell" :title="t(`notify.empty.${tab}.title`)" :body="t(`notify.empty.${tab}.body`)" />
      <div v-else class="ui-fade-in" @pointerenter="pointer = true" @pointerleave="pointer = false" @focusin="focus = true" @focusout="focus = false">
        <div v-if="current.incoming.length" class="border-b border-line-soft px-3.5 py-2">
          <UiButton block size="sm" variant="secondary" data-notify-incoming @click="feed.showIncoming()">{{ t('notify.incoming', { n: formatNumber(current.incoming.length, locale) }) }}</UiButton>
        </div>
        <section v-for="day in days" :key="day.day" :aria-label="day.when === 'earlier' ? dayHeading(day.day, locale) : t(`notify.day.${day.when}`)">
          <h3 class="px-3.5 pt-2 pb-1 text-caption font-semibold text-muted">{{ day.when === 'earlier' ? dayHeading(day.day, locale) : t(`notify.day.${day.when}`) }}</h3>
          <UiListMotion tag="ul" :keys="day.items.map((n) => n.id)">
            <NotificationRow v-for="n in day.items" :key="n.id" :item="n" :to="target(n)" :time-zone="timeZone" :access="access" :busy="confirming === n.id" @open="open" @read="read" @confirm="confirmOrder" />
          </UiListMotion>
        </section>
        <div v-if="current.error" class="px-3.5 py-3">
          <UiErrorState compact :message="t(problemMessageKey(current.error.problem))" :request-id="current.error.problem.requestId" :retrying="current.loading" @retry="feed.load(tab, true)" />
        </div>
        <div v-else-if="current.next" class="px-3.5 py-3">
          <UiButton block variant="secondary" size="sm" :loading="current.loading" @click="feed.load(tab, true)">{{ t('ui.pagination.more') }}</UiButton>
        </div>
        <p v-if="!compact && !current.next && notificationsOn" class="px-3.5 py-3.5 text-center text-caption text-muted">{{ t('notify.kept', { n: formatNumber(NOTIFY_KEEP_DAYS, locale) }) }}</p>
      </div>
    </div>

    <footer v-if="compact && tabs.length" class="flex shrink-0 items-center gap-2 border-t border-line bg-surface-page px-3.5 py-2 text-caption text-muted">
      <span class="min-w-0 flex-1">{{ notificationsOn ? t('notify.keptChoose', { n: formatNumber(NOTIFY_KEEP_DAYS, locale) }) : t('notify.choose') }}</span>
      <NuxtLink :to="{ path: '/notifications', query: tab === 'all' ? {} : { kind: tab } }" class="relative shrink-0 font-medium text-indigo hit-44 hover:underline" data-notify-all @click="emit('navigate')">{{ t('notify.seeAll') }}</NuxtLink>
    </footer>
  </section>
</template>
