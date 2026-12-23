<script setup lang="ts">
import { TransitionPresets, useTransition } from '@vueuse/core'

/** An order with a high refusal risk: the score, why, and the deposit it asks for. Sample data. */
defineProps<{ pins?: boolean }>()
const { t, locale } = useI18n()
const money = useMoney()
const { list } = useCopy()
const reasons = computed(() => list('visual.risk.reasons'))
const reduced = useReducedMotion()
const lang = computed(() => (locale.value === 'ar' ? 'ar' : 'en'))
const order = SAMPLE_ORDERS[0]! // #1048, risk 72

// The server renders the score. In view it counts up once; a little later the deposit is paid.
const root = ref<HTMLElement | null>(null)
const counting = ref(false)
const target = ref(order.risk)
const paid = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
useIntersectionObserver(root, ([e]) => {
  if (!e?.isIntersecting || counting.value) return
  counting.value = true
  if (reduced.value) return
  target.value = 0
  requestAnimationFrame(() => (target.value = order.risk))
  timer = setTimeout(() => (paid.value = true), 3600)
}, { threshold: 0.4 })
onBeforeUnmount(() => clearTimeout(timer))
const score = useTransition(target, { duration: computed(() => (reduced.value || !counting.value ? 0 : 1400)), transition: TransitionPresets.easeOutExpo })
</script>

<template>
  <div ref="root" class="card overflow-hidden text-[14px] leading-normal shadow-2" role="img" :aria-label="t('visual.risk.cardLabel')">
    <div v-if="pins" class="flex items-center gap-1.5 border-b border-line px-3 py-2.5">
      <span class="rounded-control border border-indigo-soft bg-indigo-soft px-2.5 py-0.5 text-[13px] font-medium whitespace-nowrap text-indigo-strong">{{ t('visual.risk.high') }} · 4</span>
      <span class="rounded-control border border-outline px-2.5 py-0.5 text-[13px] whitespace-nowrap">{{ t('board.riskLevels.medium') }} · 8</span>
      <span class="rounded-control border border-outline px-2.5 py-0.5 text-[13px] whitespace-nowrap">{{ t('board.riskLevels.low') }} · 11</span>
      <VisualPin :n="3" />
    </div>
    <div class="flex items-center gap-2.5 border-b border-line px-4 py-2.5">
      <span class="grid size-8 flex-none place-items-center rounded-full bg-clay-bg text-[13px] font-semibold text-clay">{{ order.name[lang].charAt(0) }}</span>
      <div class="min-w-0 flex-1">
        <div class="font-semibold">{{ order.name[lang] }}</div>
        <div class="text-caption text-muted">{{ t('chat.orderWord') }} <bdi dir="ltr">#{{ order.id }}</bdi> · <bdi>{{ money(order.amount) }}</bdi></div>
      </div>
      <span class="chip chip-bad">{{ t('visual.risk.high') }}</span>
    </div>
    <div class="px-4 pt-3.5 pb-4">
      <div class="flex items-baseline justify-between gap-3">
        <span class="text-muted">{{ t('visual.risk.label') }}</span>
        <span><strong class="text-[23px] leading-none font-bold text-danger" dir="ltr">{{ Math.round(score) }}</strong> <span class="text-caption text-muted">{{ t('visual.risk.of') }}</span></span>
      </div>
      <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-surface-sunken">
        <div class="h-full origin-left rounded-full bg-alert rtl:origin-right" :style="{ width: `${score}%` }" />
      </div>
      <ul class="mt-2">
        <li v-for="(r, i) in reasons" :key="i" class="flex items-center gap-2.5 border-b border-line-soft py-2">
          <svg class="size-3.5 flex-none text-danger" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 9v4M12 17h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z" /></svg>
          <span class="flex-1">{{ r }}</span>
          <VisualPin v-if="pins && i === 0" :n="1" />
        </li>
      </ul>
      <div class="mt-3 flex items-center justify-between gap-3 rounded-control border px-3 py-2 transition-colors duration-glide" :class="paid ? 'border-success bg-success-bg' : 'border-warning bg-warning-bg'">
        <span class="flex-1 font-medium">{{ t('visual.risk.deposit') }}</span>
        <VisualPin v-if="pins" :n="2" />
        <span :key="String(paid)" class="rise text-caption font-medium" :class="paid ? 'text-success' : 'text-warning'">{{ paid ? t('visual.risk.paid') : t('visual.risk.awaiting') }}</span>
      </div>
      <p v-if="pins" class="mt-2 text-caption text-muted">{{ t('visual.risk.limit') }}</p>
    </div>
    <div class="border-t border-line bg-surface-page px-4 py-2.5 text-caption text-muted">{{ t('board.sample') }}</div>
  </div>
</template>
