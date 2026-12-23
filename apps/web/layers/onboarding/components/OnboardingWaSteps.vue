<script setup lang="ts">
import type { MiniStepState } from '../utils/onboarding'

/** The three small steps of connecting a number: what you need, sign in and pick the number, check that messages arrive. */
defineProps<{ states: [MiniStepState, MiniStepState, MiniStepState] }>()
const { t, locale } = useI18n()
</script>

<template>
  <ol class="flex flex-col gap-x-5 gap-y-2 rounded-card border border-line-soft bg-surface-page px-3 py-2.5 md:flex-row md:flex-wrap md:items-center" :aria-label="t('whatsapp.onboard.stepsLabel')">
    <li v-for="(state, i) in states" :key="i" class="flex items-center gap-2" :aria-current="state === 'current' ? 'step' : undefined" :data-mini="state">
      <span
        class="grid size-6 shrink-0 place-items-center rounded-pill text-caption font-semibold"
        :class="{ done: 'bg-success-bg text-success', current: 'bg-indigo text-white', failed: 'bg-danger-bg text-danger', todo: 'border border-outline text-muted' }[state]"
      >
        <UiIcon v-if="state === 'done'" name="check" :size="14" />
        <UiIcon v-else-if="state === 'failed'" name="x" :size="14" />
        <span v-else dir="ltr">{{ formatNumber(i + 1, locale) }}</span>
      </span>
      <span :class="state === 'current' || state === 'failed' ? 'font-semibold text-ink' : 'text-muted'">
        {{ t(`whatsapp.onboard.steps.${i + 1}`) }}<span v-if="state === 'failed'" class="font-normal text-muted"> {{ t('onboarding.problems.stoppedHere') }}</span><span v-else-if="state === 'done'" class="sr-only"> ({{ t('home.state.done') }})</span>
      </span>
    </li>
  </ol>
</template>
