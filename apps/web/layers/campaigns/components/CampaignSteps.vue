<script setup lang="ts">
import { WIZARD_STEPS, type WizardStep } from '../utils/campaigns'

/**
 * The steps of a new campaign on a phone: where you are, what is done, and a way back to a step that is open. A
 * numbered list (the order is the meaning); the current step carries `aria-current="step"`.
 */
const props = defineProps<{ current: WizardStep; canOpen: (step: WizardStep) => boolean }>()
const emit = defineEmits<{ open: [WizardStep] }>()
const { t, locale } = useI18n()
const at = computed(() => WIZARD_STEPS.indexOf(props.current))
</script>

<template>
  <nav :aria-label="t('campaigns.wizard.steps')">
    <ol class="grid grid-cols-4 gap-1.5">
      <li v-for="(s, i) in WIZARD_STEPS" :key="s">
        <button
          type="button" class="relative w-full pb-1 text-start text-caption hit-44 disabled:cursor-not-allowed" :class="s === current ? 'font-semibold text-ink' : 'text-muted'"
          :aria-current="s === current ? 'step' : undefined" :disabled="s !== current && !canOpen(s)" @click="s !== current && emit('open', s)"
        >
          <span class="mb-1.5 block h-1 rounded-pill" :class="i <= at ? 'bg-indigo' : 'bg-line'" aria-hidden="true" />
          <span class="block truncate">{{ formatNumber(i + 1, locale) }}. {{ t(`campaigns.compose.short.${s}`) }}</span>
        </button>
      </li>
    </ol>
  </nav>
</template>
