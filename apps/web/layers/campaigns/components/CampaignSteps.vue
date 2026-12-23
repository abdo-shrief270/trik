<script setup lang="ts">
import { WIZARD_STEPS, type WizardStep } from '../utils/campaigns'

/**
 * The steps of a new campaign on a phone (W31-M): four bars with their names, where you are, what is done, and a
 * way back to a step that is open. A numbered list (the order is the meaning); the current step carries
 * `aria-current="step"`.
 */
const props = defineProps<{ current: WizardStep; canOpen: (step: WizardStep) => boolean }>()
const emit = defineEmits<{ open: [WizardStep] }>()
const { t, locale } = useI18n()
const at = computed(() => WIZARD_STEPS.indexOf(props.current))
</script>

<template>
  <nav :aria-label="t('campaigns.wizard.steps')">
    <ol class="grid grid-cols-4 gap-1.5">
      <li v-for="(s, i) in WIZARD_STEPS" :key="s" class="min-w-0">
        <button
          type="button"
          class="relative flex min-h-11 w-full min-w-0 flex-col gap-1.5 rounded-control text-start text-caption disabled:cursor-not-allowed"
          :class="s === current ? 'font-semibold text-ink' : 'text-muted enabled:hover:text-ink'"
          :aria-current="s === current ? 'step' : undefined"
          :disabled="s !== current && !canOpen(s)"
          @click="s !== current && emit('open', s)"
        >
          <span class="h-[3px] w-full rounded-pill" :class="i <= at ? 'bg-indigo' : 'bg-line'" aria-hidden="true" />
          <span class="w-full truncate">
            {{ t('campaigns.compose.stepN', { n: formatNumber(i + 1, locale), label: t(`campaigns.compose.step.${s}`) }) }}
            <span v-if="i < at" class="sr-only">({{ t('campaigns.wizard.done') }})</span>
          </span>
        </button>
      </li>
    </ol>
  </nav>
</template>
