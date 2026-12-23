<script setup lang="ts">
/** One order's way up the confirmation ladder: message, reminder, call queue, confirmed. Sample data. */
const props = defineProps<{ pins?: boolean }>()
const { t, locale } = useI18n()
const money = useMoney()
const { list } = useCopy()
const reduced = useReducedMotion()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))
const order = SAMPLE_ORDERS[7]! // #1052

interface Step { title: string; body: string; chip: string; tone: string; time: string; pin?: number }
const rows = computed<Step[]>(() => {
  const s = list<{ title: string; body: string }>('visual.confirm.steps')
  const sent: Step = { ...s[0]!, chip: t('board.steps.whatsapp'), tone: 'chip-info', time: '09:10', pin: 1 }
  const change: Step = { title: t('visual.confirm.change.title'), body: t('visual.confirm.change.body'), chip: t('visual.confirm.change.chip'), tone: 'chip-ok', time: '09:26', pin: 2 }
  const reminder: Step = { ...s[1]!, chip: t('board.steps.reminder'), tone: 'chip-warn', time: '11:10' }
  const call: Step = { ...s[2]!, chip: t('board.steps.call'), tone: 'chip-mute', time: '15:10' }
  const done: Step = { ...s[3]!, chip: t('board.steps.trikd'), tone: 'chip-trik', time: '15:24' }
  return props.pins ? [sent, change, reminder, done] : [sent, reminder, call, done]
})
const LAST = 3

// The server renders every step. When the card is still below the fold, its steps arrive one after the other, once.
const root = ref<HTMLElement | null>(null)
const shown = ref(LAST + 1)
let armed = false
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => {
  if (reduced.value || !root.value || root.value.getBoundingClientRect().top < window.innerHeight) return
  armed = true
  shown.value = 1
})
useIntersectionObserver(root, ([e]) => {
  if (!e?.isIntersecting || !armed) return
  armed = false
  timer = setInterval(() => { if (++shown.value > LAST) clearInterval(timer) }, 700)
}, { threshold: 0.3 })
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div ref="root" class="card overflow-hidden text-[14px] leading-normal shadow-2" role="img" :aria-label="t('visual.confirm.label')">
    <div class="flex items-center gap-2.5 border-b border-line px-4 py-2.5">
      <span class="grid size-8 flex-none place-items-center rounded-full bg-success-bg text-[13px] font-semibold text-success">{{ order.name[lang].charAt(0) }}</span>
      <div class="min-w-0">
        <div class="font-semibold">{{ order.name[lang] }}</div>
        <div class="text-caption text-muted">{{ t('chat.orderWord') }} <bdi dir="ltr">#{{ order.id }}</bdi> · <bdi>{{ money(order.amount) }}</bdi> · {{ t('visual.confirm.cod') }}</div>
      </div>
    </div>
    <ol class="px-4">
      <li v-for="(s, i) in rows" :key="i" class="flex gap-3 transition-opacity duration-glide" :class="i < shown ? '' : 'opacity-0'">
        <span class="flex w-2.5 flex-none flex-col items-center" aria-hidden="true">
          <span class="mt-4.5 size-2.5 flex-none rounded-full border-2" :class="i === LAST ? 'border-(--trik-color-on-lime) bg-lime' : 'border-indigo bg-indigo-soft'" />
          <span v-if="i < LAST" class="mt-1 w-0.5 flex-1 bg-line" />
        </span>
        <div class="min-w-0 flex-1 border-b border-line-soft py-3" :class="i === LAST ? 'border-b-0' : ''">
          <div class="flex items-center gap-2">
            <span class="flex-1 font-semibold">{{ s.title }}</span>
            <VisualPin v-if="pins && s.pin" :n="s.pin" />
            <span class="chip" :class="[s.tone, i === LAST && i < shown ? 'ring-once' : '']">{{ s.chip }}</span>
            <span class="w-9 text-end text-caption text-muted max-sm:hidden" dir="ltr">{{ s.time }}</span>
          </div>
          <div class="text-caption text-muted"><span class="sm:hidden"><bdi dir="ltr">{{ s.time }}</bdi> · </span>{{ s.body }}</div>
        </div>
      </li>
    </ol>
    <div v-if="pins" class="flex items-center gap-2 border-t border-line-soft bg-surface-selected px-4 py-2.5">
      <strong class="flex-1 font-semibold text-indigo-strong">{{ t('visual.confirm.selected') }}</strong>
      <VisualPin :n="3" />
      <span class="chip bg-indigo text-white">{{ t('board.confirm') }}</span>
      <span class="chip chip-out bg-surface">{{ t('visual.confirm.remind') }}</span>
      <span class="chip chip-out bg-surface">{{ t('visual.confirm.call') }}</span>
    </div>
    <div class="border-t border-line bg-surface-page px-4 py-2.5 text-caption text-muted">{{ t('board.sample') }}</div>
  </div>
</template>
