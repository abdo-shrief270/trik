<script setup lang="ts">
import { platformName } from '../../settings/utils/stores'
import type { TimelineItem } from '../../ui/components/UiTimeline.vue'
import { orderMoments } from '../utils/setupFlow'

/**
 * "Your first order, confirmed" (W52), from the shop's own orders: the latest one confirmed, its total and what happened
 * to it. Until there is one it says what is being waited for. The 3D mark turns once here, never on a list.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const { enabled } = useFeatures()
const { can } = usePermissions()
const { data, status, refresh } = useAsyncData(
  () => `setup-first-order:${session.workspaceId}`,
  async () => {
    if (!session.workspaceId || !enabled('orders') || !can('orders.orders.view')) return null
    try {
      return (await call(useApi().GET('/orders', { params: { ...inWorkspace(), query: { status: 'confirmed', per_page: 2 } } }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [() => session.workspaceId, () => can('orders.orders.view')], default: () => null },
)
const order = computed(() => data.value?.[0] ?? null)
// how it went, in three moments at most; an order whose history says none of them (an old import) shows none
const { data: moments } = useAsyncData(
  () => `setup-order-story:${order.value?.id ?? ''}`,
  async () => {
    const id = order.value?.id
    return id ? await call(useApi().GET('/orders/{order}/timeline', { params: { ...inWorkspace(), path: { order: id } } })).then((r) => orderMoments(r.data ?? [])).catch(() => []) : []
  },
  { default: () => [] },
)
const when = useWhen()
const LOOK = { arrived: ['orders', 'info'], asked: ['chat', 'info'], confirmed: ['check', 'success'] } as const
const story = computed<TimelineItem[]>(() => moments.value.map((m) => {
  const source = order.value?.source
  const from = source && source !== 'chat' && source !== 'custom' ? platformName(source) : null
  const title = m.id === 'arrived' ? (from ? t('setup.first.story.arrivedFrom', { store: from }) : t('setup.first.story.arrived')) : t(`setup.first.story.${m.id === 'confirmed' && m.byTeam ? 'confirmedTeam' : m.id}`)
  return { id: m.id, title, meta: when(m.at, true), icon: LOOK[m.id][0], tone: LOOK[m.id][1] }
}))
/** With more than one confirmed, this is the latest and not the first. */
const first = computed(() => data.value?.length === 1)
// it is watched for: the moment a customer confirms is the moment to show
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => !order.value && document.visibilityState === 'visible' && void refresh(), 15_000)))
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <UiSkeletonRows v-if="status === 'pending' && !order" shape="lines" :rows="4" />
  <div v-else-if="order">
    <h2 tabindex="-1" class="font-display text-h1 font-bold outline-none">{{ t(first ? 'setup.first.title' : 'setup.first.latest') }}</h2>
    <p class="mt-1 text-muted">{{ t('setup.first.sub') }}</p>
    <div class="mt-4 grid items-start gap-5 md:grid-cols-[minmax(0,17rem)_minmax(0,1fr)]">
      <div class="on-dark flex flex-col items-center rounded-card bg-night px-4 py-6 text-center text-white" data-first-order>
        <UiTrik3D scene="success" :size="96" />
        <p class="mt-3 font-display text-h2 font-bold">{{ t('setup.first.trikd', { n: orderNo(order.number) }) }}</p>
        <p class="mt-0.5 text-caption text-mist"><bdi>{{ order.customer?.name || '' }}</bdi><template v-if="order.customer?.name"> · </template>{{ formatMoney(order.total, locale) }}</p>
      </div>
      <UiTimeline v-if="story.length" :items="story" :label="t('setup.first.story.label')">
        <template #item="{ item }"><UiChip v-if="item.id === 'confirmed'" class="mt-1" tone="trik" icon="check">{{ t('order.status.confirmed') }}</UiChip></template>
      </UiTimeline>
    </div>
    <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-line pt-4"><slot name="next" /><NuxtLink to="/confirmations" class="relative text-indigo hit-44 hover:underline">{{ t('setup.first.board') }}</NuxtLink></div>
  </div>
  <div v-else>
    <h2 tabindex="-1" class="font-display text-h1 font-bold outline-none">{{ t('setup.first.waiting') }}</h2>
    <p class="mt-1 max-w-xl text-muted">{{ t('setup.first.waitingBody') }}</p>
    <div class="mt-4 flex flex-wrap items-center gap-3"><slot name="next" />
      <UiButton v-if="enabled('orders') && can('orders.orders.create')" variant="secondary" to="/orders/new">{{ t('setup.first.create') }}</UiButton>
    </div>
  </div>
</template>
