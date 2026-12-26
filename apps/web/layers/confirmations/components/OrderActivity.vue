<script setup lang="ts">
import { RUN_OUTCOMES, RUN_STATUSES, eventLook, eventView } from '../utils/board'
import type { TimelineItem } from '../../ui/components/UiTimeline.vue'

/**
 * Where an order's WhatsApp confirmation stands, and its timeline, newest first (the board's panel, the order page).
 * `names`: who did it, by user id (the order page knows the team). `#actions` sits at the end of the title row,
 * `#note` under it. A long history shows its latest entries; the rest is one tap away.
 */
const props = withDefaults(defineProps<{ orderId: string; refreshKey?: number; level?: 2 | 3; names?: Record<string, string> }>(), { refreshKey: 0, level: 3, names: () => ({}) })
const { t, locale } = useI18n()
const session = useSessionStore()
const SHORT = 8

const { data, status } = useAsyncData(
  () => `order-activity:${props.orderId}:${props.refreshKey ?? 0}`,
  async () => {
    const p = { ...inWorkspace(), path: { order: props.orderId } }
    const [run, timeline] = await Promise.all([
      call(useApi().GET('/orders/{order}/confirmation', { params: p })).then((r) => r.data ?? null).catch(() => null),
      call(useApi().GET('/orders/{order}/timeline', { params: p })).then((r) => r.data ?? []).catch(() => []),
    ])
    return { run, timeline }
  },
  { watch: [() => props.orderId, () => props.refreshKey] },
)

const whenAt = useWhen()
const when = (iso?: string | null) => whenAt(iso, true)
// A status or outcome this build has no words for reads "Other", never a raw code.
const runStatus = (s?: string | null) => ((RUN_STATUSES as readonly string[]).includes(s ?? '') ? t(`board.run.statusName.${s}`) : t('board.run.other'))
const runOutcome = (s?: string | null) => ((RUN_OUTCOMES as readonly string[]).includes(s ?? '') ? t(`board.run.outcomeName.${s}`) : t('board.run.other'))
const statusName = (s: string) => (s ? t(`order.status.${s}`, s) : '')
const storeName = (s?: string) => ({ shopify: 'Shopify', easyorders: 'EasyOrders', woocommerce: 'WooCommerce', sheets: 'Google Sheets', custom: t('board.source.custom') } as Record<string, string>)[s ?? ''] ?? s ?? ''
const actor = (id?: string | null) => (!id ? '' : id === session.user?.id ? t('inbox.youName') : props.names[id] ?? '')

const all = ref(false)
watch(() => props.orderId, () => (all.value = false))
const items = computed<TimelineItem[]>(() => [...(data.value?.timeline ?? [])].reverse().map((e, i, list) => {
  const v = eventView(e)
  const who = actor(e.actor_id)
  return {
    id: `${list.length - i}:${e.type}`,
    title: isolate(t(v.key, { ...v.params, from: statusName(v.params.from ?? ''), to: statusName(v.params.to ?? ''), store: storeName(v.params.store), ...(v.params.amount && v.params.currency ? { amount: formatMoney({ amount: Number(v.params.amount), currency: v.params.currency }, locale.value) } : {}) })),
    meta: isolate([sentenceStart(when(e.at)), who ? t('order.page.by', { name: isolate(who) }) : ''].filter(Boolean).join(' ')),
    ...eventLook(e.type, e.data),
  }
}))
const shown = computed(() => (all.value ? items.value : items.value.slice(0, SHORT)))
</script>

<template>
  <section :aria-label="t('board.timeline')">
    <div class="flex min-h-7 flex-wrap items-center justify-between gap-2">
      <component :is="level === 2 ? 'h2' : 'h3'" :class="level === 2 ? 'text-title font-semibold' : 'font-semibold'">{{ t('board.timeline') }}</component>
      <slot name="actions" />
    </div>
    <slot name="note" />

    <div v-if="status === 'pending' && !data" class="mt-3 space-y-3" aria-busy="true"><UiSkeleton class="h-12 w-full" /><UiSkeleton class="h-4 w-56" /><UiSkeleton class="h-4 w-40" /></div>
    <template v-else>
      <!-- the confirmation run: one quiet line of facts -->
      <p v-if="!data?.run" class="mt-2 text-caption text-muted">{{ t('board.run.none') }}</p>
      <dl v-else class="mt-2.5 grid grid-cols-2 gap-x-3 gap-y-2 rounded-control bg-surface-sunken px-3 py-2.5 text-caption" :aria-label="t('board.run.title')">
        <div><dt class="text-muted">{{ t('board.run.title') }}</dt><dd class="font-medium">{{ runStatus(data.run.status) }}</dd></div>
        <div><dt class="text-muted">{{ t('board.run.messages') }}</dt><dd class="font-medium tabular-nums">{{ data.run.messages_sent ?? 0 }} · {{ t('board.run.reminders', { n: data.run.reminders_sent ?? 0 }, data.run.reminders_sent ?? 0) }}</dd></div>
        <div v-if="data.run.outcome"><dt class="text-muted">{{ t('board.run.outcome') }}</dt><dd class="font-medium">{{ runOutcome(data.run.outcome) }}</dd></div>
        <div v-if="data.run.next_action_at"><dt class="text-muted">{{ t('board.run.next') }}</dt><dd class="font-medium">{{ sentenceStart(when(data.run.next_action_at)) }}</dd></div>
      </dl>
      <UiTimeline v-if="shown.length" class="mt-4" :label="t('board.timeline')" :items="shown" />
      <button v-if="items.length > SHORT" type="button" class="relative mt-1 text-caption font-medium text-indigo hit-44 hover:underline" :aria-expanded="all" @click="all = !all">{{ all ? t('board.timelineLess') : t('board.timelineAll', { n: items.length }) }}</button>
    </template>
  </section>
</template>
