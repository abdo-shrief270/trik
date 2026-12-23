<script setup lang="ts">
/**
 * For an empty work screen: the setup step that is missing before anything can show up here, with its button
 * ("Connect WhatsApp", "Turn on confirmation"…), or the default slot when nothing is missing.
 *
 *   <SetupHint :needs="['whatsapp', 'template', 'store', 'confirmation']"> …the usual buttons… </SetupHint>
 *
 * A step someone else must do (no permission), or one waiting for Meta's review, is named without a button.
 */
const props = defineProps<{ needs: StepId[] }>()
const { t } = useI18n()
const { steps } = useSetup()
const step = computed(() => missingStep(steps.value, props.needs))
const position = computed(() => (step.value ? steps.value.findIndex((s) => s.id === step.value!.id) + 1 : 0))
</script>

<template>
  <div v-if="step" class="flex w-full flex-col items-center gap-3">
    <p class="text-caption text-muted">
      <span class="font-semibold text-ink">{{ t('home.missing', { n: position, total: steps.length, title: t(`home.steps.${step.id}.title`) }) }}</span>
      {{ step.state === 'pending' ? t('home.state.pending') : t(`home.steps.${step.id}.body`) }}
    </p>
    <UiButton v-if="step.state === 'todo'" :to="step.to" size="sm">{{ t(`home.steps.${step.id}.action`) }}</UiButton>
  </div>
  <slot v-else />
</template>
