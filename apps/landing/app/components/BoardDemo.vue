<script setup lang="ts">
/**
 * The confirmation board, confirming itself: every tick one open order climbs a step of the ladder, and a confirmed
 * one gets the lime chip with its one short ring. Sample data, five rows.
 */
const { t, locale } = useI18n()
const money = useMoney()
const reduced = useReducedMotion()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))

interface Row extends SampleOrder {
  step: LadderStep
  flash: boolean
}

// The first paint (and the page without JavaScript) shows the ladder at work, as drawn: one order on each step.
const START: LadderStep[] = ['trikd', 'whatsapp', 'deposit', 'reminder', 'call']
const initial = (): Row[] => SAMPLE_ORDERS.slice(0, 5).map((o, i) => ({ ...o, step: START[i]!, flash: false }))
const rows = ref<Row[]>(initial())

const done = computed(() => rows.value.every((r) => r.step === 'trikd'))

function tick() {
  const open = rows.value.filter((r) => r.step !== 'trikd')
  if (!open.length) return
  const row = open[Math.floor(Math.random() * open.length)]!
  row.step = nextStep(row.step, row.risk)
  if (row.step === 'trikd') {
    row.flash = true
    setTimeout(() => (row.flash = false), 700)
  }
}

const root = ref<HTMLElement | null>(null)
const inView = ref(false)
useIntersectionObserver(root, ([e]) => (inView.value = !!e?.isIntersecting), { threshold: 0.3 })
const { pause, resume } = useIntervalFn(tick, 1700, { immediate: false })
watch([inView, reduced], ([v, r]) => (v && !r ? resume() : pause()), { immediate: true })

function replay() {
  rows.value = SAMPLE_ORDERS.slice(0, 5).map((o) => ({ ...o, step: 'whatsapp', flash: false }))
}

const stepClass: Record<LadderStep, string> = {
  whatsapp: 'chip-info',
  reminder: 'chip-warn',
  deposit: 'chip-warn',
  call: 'chip-mute',
  trikd: 'chip-trik',
}
</script>

<template>
  <!-- relative: keeps the sr-only caption inside this box (in RTL it otherwise sits off-screen and widens the page) -->
  <div ref="root" class="card relative overflow-hidden text-[14px] leading-normal">
    <table class="w-full border-collapse">
      <caption class="sr-only">{{ t('board.caption') }}</caption>
      <thead class="max-sm:sr-only">
        <tr class="bg-surface-page text-caption text-muted">
          <th scope="col" class="border-b border-line px-3 py-2 text-start font-medium whitespace-nowrap">{{ t('board.order') }}</th>
          <th scope="col" class="border-b border-line px-3 py-2 text-start font-medium whitespace-nowrap">{{ t('board.customer') }}</th>
          <th scope="col" class="border-b border-line px-3 py-2 text-start font-medium whitespace-nowrap">{{ t('board.step') }}</th>
          <th scope="col" class="border-b border-line px-3 py-2 text-end font-medium whitespace-nowrap max-sm:hidden">{{ t('board.total') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.id" class="bg-surface">
          <td class="border-b border-line-soft px-3 py-2.5 align-middle max-sm:pe-0 max-sm:align-top"><strong class="font-semibold" dir="ltr">#{{ row.id }}</strong></td>
          <td class="border-b border-line-soft px-3 py-2.5 align-middle">
            {{ row.name[lang] }}
            <div class="text-caption text-muted sm:hidden"><bdi>{{ money(row.amount) }}</bdi></div>
          </td>
          <td class="border-b border-line-soft px-3 py-2.5 align-middle max-sm:text-end">
            <span :key="row.step" class="chip rise" :class="[stepClass[row.step], row.flash ? 'ring-once' : '']">{{ t(`board.steps.${row.step}`) }}</span>
          </td>
          <td class="border-b border-line-soft px-3 py-2.5 text-end align-middle whitespace-nowrap max-sm:hidden"><bdi>{{ money(row.amount) }}</bdi></td>
        </tr>
      </tbody>
    </table>
    <div class="flex min-h-11 items-center justify-between gap-3 px-3 text-caption text-muted max-sm:bg-surface-page">
      <span>{{ t('board.sample') }}</span>
      <button v-if="done" type="button" class="relative inline-flex min-h-8 items-center gap-1.5 rounded-control border border-outline bg-surface px-2.5 font-medium text-text hit-44 hover:bg-surface-hover" @click="replay">
        <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8" /><path d="M3 3v5h5" /></svg>
        {{ t('board.reset') }}
      </button>
    </div>
  </div>
</template>
