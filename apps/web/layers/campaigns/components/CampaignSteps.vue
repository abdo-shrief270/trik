<script setup lang="ts">
import { WIZARD_STEPS, type WizardStep } from '../utils/campaigns'

/**
 * The wizard's steps: where you are, what is done, and a way back to a step that is open. A numbered list (the
 * order is the meaning); the current step carries `aria-current="step"`.
 */
const props = defineProps<{ current: WizardStep; canOpen: (step: WizardStep) => boolean }>()
const emit = defineEmits<{ open: [WizardStep] }>()
const { t } = useI18n()
const at = computed(() => WIZARD_STEPS.indexOf(props.current))
</script>

<template>
  <nav :aria-label="t('campaigns.wizard.steps')">
    <ol class="flex items-center gap-1 sm:gap-2">
      <li v-for="(s, i) in WIZARD_STEPS" :key="s" class="flex min-w-0 items-center gap-1 sm:gap-2" :class="i < WIZARD_STEPS.length - 1 ? 'flex-1' : ''">
        <button
          type="button"
          class="flex min-h-11 min-w-0 items-center gap-2 rounded-control px-1.5 text-start text-sm disabled:cursor-not-allowed sm:px-2"
          :class="s === current ? 'font-semibold text-ink' : 'text-muted enabled:hover:text-ink'"
          :aria-current="s === current ? 'step' : undefined"
          :disabled="s !== current && !canOpen(s)"
          @click="s !== current && emit('open', s)"
        >
          <span
            class="flex size-7 shrink-0 items-center justify-center rounded-chip text-caption font-semibold tabular-nums"
            :class="s === current ? 'bg-indigo text-white' : i < at ? 'bg-indigo-soft text-indigo-strong' : 'border border-line-strong text-muted'"
          >
            <UiIcon v-if="i < at" name="check" :size="14" :label="t('campaigns.wizard.done')" />
            <template v-else>{{ i + 1 }}</template>
          </span>
          <span class="truncate" :class="s === current ? '' : 'max-sm:sr-only'">{{ t(`campaigns.wizard.step.${s}`) }}</span>
        </button>
        <span v-if="i < WIZARD_STEPS.length - 1" class="h-px min-w-3 flex-1 bg-line" aria-hidden="true" />
      </li>
    </ol>
  </nav>
</template>
