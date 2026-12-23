<script setup lang="ts">
/** One order's way up the confirmation ladder: message, reminder, call queue, confirmed. Sample data. */
const { t, locale } = useI18n()
const { list } = useCopy()
const reduced = useReducedMotion()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))
const order = SAMPLE_ORDERS[7]! // #1052

const steps = computed(() => list<{ title: string; body: string }>('visual.confirm.steps'))
const meta = [
  { chip: 'whatsapp', tone: 'chip-info', time: '09:10' },
  { chip: 'reminder', tone: 'chip-warn', time: '11:10' },
  { chip: 'call', tone: 'chip-mute', time: '15:10' },
  { chip: 'trikd', tone: 'chip-trik', time: '15:24' },
] as const

// The server renders every step. In view, they arrive one after the other, once.
const root = ref<HTMLElement | null>(null)
const shown = ref(meta.length)
let started = false
useIntersectionObserver(root, ([e]) => {
  if (!e?.isIntersecting || started || reduced.value) return
  started = true
  shown.value = 1
  const timer = setInterval(() => { if (++shown.value >= meta.length) clearInterval(timer) }, 900)
  onScopeDispose(() => clearInterval(timer))
}, { threshold: 0.4 })
</script>

<template>
  <div ref="root" class="card overflow-hidden text-[14px] leading-normal shadow-2" role="img" :aria-label="t('visual.confirm.label')">
    <div class="flex items-center gap-2.5 border-b border-line px-4 py-2.5">
      <span class="grid size-8 flex-none place-items-center rounded-full bg-success-bg text-[13px] font-semibold text-success">{{ order.name[lang].charAt(0) }}</span>
      <div class="min-w-0">
        <div class="font-semibold">{{ order.name[lang] }}</div>
        <div class="text-caption text-muted">{{ t('chat.orderWord') }} <bdi dir="ltr">#{{ order.id }}</bdi> · <bdi dir="ltr">EGP {{ formatNumber(order.amount) }}</bdi> · {{ t('visual.confirm.cod') }}</div>
      </div>
    </div>
    <ol class="px-4">
      <li v-for="(s, i) in steps" :key="i" class="flex gap-3 border-b border-line-soft py-3 transition-opacity duration-glide last:border-b-0" :class="i < shown ? '' : 'opacity-0'">
        <span class="mt-1.5 size-2.5 flex-none rounded-full border-2" :class="i === meta.length - 1 ? 'border-(--trik-color-on-lime) bg-lime' : 'border-indigo bg-surface'" aria-hidden="true" />
        <div class="min-w-0 flex-1">
          <div class="font-semibold">{{ s.title }}</div>
          <div class="text-caption text-muted">{{ s.body }}</div>
        </div>
        <div class="flex flex-none flex-col items-end gap-1 sm:flex-row sm:items-center sm:gap-2.5">
          <span class="chip" :class="[meta[i]!.tone, i === meta.length - 1 && i < shown ? 'ring-once' : '']">{{ t(`board.steps.${meta[i]!.chip}`) }}</span>
          <span class="text-caption text-muted" dir="ltr">{{ meta[i]!.time }}</span>
        </div>
      </li>
    </ol>
    <div class="border-t border-line bg-surface-page px-4 py-2.5 text-caption text-muted">{{ t('board.sample') }}</div>
  </div>
</template>
