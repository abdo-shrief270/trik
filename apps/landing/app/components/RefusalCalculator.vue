<script setup lang="ts">
import { TransitionPresets, useTransition } from '@vueuse/core'

const { t } = useI18n()
const reduced = useReducedMotion()

// Example values only; the visitor moves them to their own numbers.
const input = reactive<RefusalInput>({ orders: 1000, rate: 25, ship: 60, ad: 40 })
const cost = computed(() => refusalCost(input))
const split = computed(() => refusalSplit(cost.value))

const duration = computed(() => (reduced.value ? 0 : 700))
const opts = { duration, transition: TransitionPresets.easeOutExpo }
const total = useTransition(() => cost.value.total, opts)
const refused = useTransition(() => cost.value.refused, opts)
const shipping = useTransition(() => cost.value.shipping, opts)
const ads = useTransition(() => cost.value.ads, opts)

const money = useMoney()

const sliders = computed(() => [
  { key: 'orders' as const, label: t('calc.orders'), min: 50, max: 10000, step: 50, show: (n: number) => formatNumber(n) },
  { key: 'rate' as const, label: t('calc.rate'), min: 0, max: 60, step: 1, show: (n: number) => `${formatNumber(n)}%` },
  { key: 'ship' as const, label: t('calc.ship'), min: 20, max: 150, step: 5, show: money },
  { key: 'ad' as const, label: t('calc.ad'), min: 0, max: 200, step: 5, show: money },
])

const fill = (v: number, min: number, max: number) => `${((v - min) / (max - min)) * 100}%`
</script>

<template>
  <div class="grid grid-cols-1 gap-4 lg:grid-cols-[1.15fr_1fr]">
    <div class="card flex flex-col justify-between gap-3 p-5 md:gap-4 md:p-7">
      <div v-for="s in sliders" :key="s.key">
        <div class="flex items-baseline justify-between gap-4">
          <label :for="`calc-${s.key}`" class="text-[15.5px] font-medium">{{ s.label }}</label>
          <output :for="`calc-${s.key}`" class="text-[20px] font-bold">{{ s.show(input[s.key]) }}</output>
        </div>
        <div class="range-hit">
          <input :id="`calc-${s.key}`" v-model.number="input[s.key]" type="range" :min="s.min" :max="s.max" :step="s.step" :aria-valuetext="s.show(input[s.key])" class="range" :style="{ '--fill': fill(input[s.key], s.min, s.max) }">
        </div>
      </div>
    </div>

    <div class="flex flex-col rounded-card border border-indigo-soft bg-surface-selected p-5 md:p-7">
      <p class="text-[15.5px] text-soft">{{ t('calc.lost') }}</p>
      <!-- the number counts up to its value: a screen reader hears the value, once -->
      <p class="sr-only" aria-live="polite">{{ money(cost.total) }}</p>
      <p class="mt-1.5 text-[46px] leading-[1.1] font-bold tracking-[-0.03em] md:text-[64px]" aria-hidden="true">
        <bdi class="inline-flex items-baseline gap-[.2em] rtl:flex-row-reverse">
          <span class="text-[.42em] font-semibold tracking-normal text-muted">{{ t('calc.currency') }}</span>
          <span dir="ltr">{{ formatNumber(total) }}</span>
        </bdi>
      </p>
      <div role="img" :aria-label="t('calc.split', { shipping: t('calc.shipping'), a: split.shipping, ads: t('calc.ads'), b: split.ads })" class="mt-5 flex h-2.5 gap-0.5 overflow-hidden rounded-full bg-surface-sunken">
        <span class="bg-indigo transition-[flex-basis] duration-glide" :style="{ flex: `0 0 ${split.shipping}%` }" />
        <span class="bg-indigo-tint" :class="cost.total > 0 ? 'flex-1' : ''" />
      </div>
      <dl class="mt-3.5 text-[15.5px]">
        <div class="flex items-center gap-2.5 border-t border-indigo-soft py-2.5">
          <dt class="flex-1 text-soft">{{ t('calc.refused') }}</dt>
          <dd class="font-semibold" dir="ltr">{{ formatNumber(refused) }}</dd>
        </div>
        <div class="flex items-center gap-2.5 border-t border-indigo-soft py-2.5">
          <span class="size-2 flex-none rounded-[2px] bg-indigo" aria-hidden="true" />
          <dt class="flex-1 text-soft">{{ t('calc.shipping') }}</dt>
          <dd class="font-semibold">{{ money(shipping) }}</dd>
        </div>
        <div class="flex items-center gap-2.5 border-t border-indigo-soft py-2.5">
          <span class="size-2 flex-none rounded-[2px] bg-indigo-tint" aria-hidden="true" />
          <dt class="flex-1 text-soft">{{ t('calc.ads') }}</dt>
          <dd class="font-semibold">{{ money(ads) }}</dd>
        </div>
      </dl>
      <p class="mt-auto border-t border-indigo-soft pt-3.5 text-[14.5px] text-soft">{{ t('calc.disclaimer') }}</p>
    </div>
  </div>
</template>
