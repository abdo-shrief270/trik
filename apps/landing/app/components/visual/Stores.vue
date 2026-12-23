<script setup lang="ts">
/** Orders from each store and from the chat land in one queue. Sample data, three rows. */
defineProps<{ pins?: boolean }>()
const { t, locale } = useI18n()
const reduced = useReducedMotion()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))

const sources = computed(() => [
  { key: 'shopify', label: 'Shopify', from: t('visual.stores.from', { store: 'Shopify' }), latin: true },
  { key: 'easyorders', label: 'EasyOrders', from: t('visual.stores.from', { store: 'EasyOrders' }), latin: true },
  { key: 'whatsapp', label: t('visual.stores.whatsapp'), from: t('visual.stores.taken'), latin: false },
])
const STEPS: LadderStep[] = ['whatsapp', 'reminder', 'trikd']
const TONE: Record<LadderStep, string> = { whatsapp: 'chip-info', reminder: 'chip-warn', deposit: 'chip-warn', call: 'chip-mute', trikd: 'chip-trik' }

// Orders drop into the queue from alternating sources.
interface Item { uid: number; order: number; source: number; step: LadderStep }
const queue = ref<Item[]>([0, 1, 2].map((i) => ({ uid: i, order: i, source: i, step: STEPS[i]! })))
let uid = 3
const pulse = ref(-1)

function drop() {
  const source = uid % 3
  pulse.value = source
  setTimeout(() => (pulse.value = -1), 700)
  queue.value.unshift({ uid, order: uid % SAMPLE_ORDERS.length, source, step: 'whatsapp' })
  uid++
  if (queue.value.length > 3) queue.value.pop()
}

const root = ref<HTMLElement | null>(null)
const inView = ref(false)
useIntersectionObserver(root, ([e]) => (inView.value = !!e?.isIntersecting))
const { pause, resume } = useIntervalFn(drop, 2200, { immediate: false })
watch([inView, reduced], ([v, r]) => (v && !r ? resume() : pause()), { immediate: true })
</script>

<template>
  <div ref="root" class="card overflow-hidden text-[14px] leading-normal shadow-2" role="img" :aria-label="t('visual.stores.label')">
    <div class="grid grid-cols-1 items-center gap-3 p-3.5 sm:grid-cols-[1fr_auto_1.15fr]">
      <ul class="grid gap-2.5">
        <li v-for="(s, i) in sources" :key="s.key" class="flex items-center justify-between gap-2 rounded-control border px-3 py-2 transition-colors duration-glide" :class="pulse === i ? 'border-indigo bg-surface-selected' : 'border-line'">
          <bdi class="flex-1 font-semibold">{{ s.label }}</bdi>
          <VisualPin v-if="pins && i !== 1" :n="i === 0 ? 1 : 2" />
          <span class="chip chip-info">{{ t('visual.stores.new') }}</span>
        </li>
      </ul>
      <svg class="mx-auto size-5 text-indigo max-sm:rotate-90 rtl:sm:-scale-x-100" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6" /></svg>
      <div class="rounded-control border border-line">
        <div class="flex items-center gap-2 border-b border-line px-3 py-2">
          <span class="flex-1 font-semibold">{{ t('visual.stores.into') }}</span>
          <template v-if="pins"><span class="text-caption text-muted">{{ t('visual.stores.once') }}</span><VisualPin :n="3" /></template>
        </div>
        <TransitionGroup tag="ul" class="relative" move-class="transition-transform duration-glide ease-out-expo" enter-active-class="transition duration-glide ease-out-expo" enter-from-class="opacity-0 -translate-y-2" leave-active-class="absolute inset-x-0 transition duration-fast" leave-to-class="opacity-0">
          <li v-for="q in queue" :key="q.uid" class="flex items-center gap-2.5 border-b border-line-soft bg-surface px-3 py-2 last:border-b-0">
            <strong class="flex-none font-semibold" dir="ltr">#{{ SAMPLE_ORDERS[q.order]!.id + Math.floor(q.uid / SAMPLE_ORDERS.length) * 9 }}</strong>
            <div class="min-w-0 flex-1">
              <div class="truncate">{{ SAMPLE_ORDERS[q.order]!.name[lang] }}</div>
              <div class="truncate text-caption text-muted">{{ sources[q.source]!.from }}</div>
            </div>
            <span class="chip flex-none" :class="TONE[q.step]">{{ t(`board.steps.${q.step}`) }}</span>
          </li>
        </TransitionGroup>
      </div>
    </div>
    <div class="border-t border-line bg-surface-page px-4 py-2.5 text-caption text-muted">{{ t('board.sample') }}</div>
  </div>
</template>
