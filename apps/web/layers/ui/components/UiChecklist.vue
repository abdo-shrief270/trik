<script lang="ts">
export interface ChecklistItem {
  id: string
  title: string
  /** What it is and why it matters: shown for the highlighted step only. */
  body?: string
  /** `pending`: waiting on someone else (Meta's review). `blocked`: needs an earlier step. */
  state: 'todo' | 'pending' | 'done' | 'blocked'
  /** A short note beside the title: "2 min", "Waiting for Meta". */
  meta?: string
  actionLabel?: string
  to?: string
}
</script>

<script setup lang="ts">
/**
 * A setup checklist: progress, every step with its state, and the next step opened with its one primary action.
 * Done steps collapse to a ticked title. On phones the action goes under the text (no squeezed columns).
 *
 *   <UiChecklist :title="t('home.setup')" :steps="steps" @action="(step) => track(step.id)" />
 *
 * A step with `to` renders its action as a link; without it the click arrives in `@action`. The `#action` slot
 * (`{ step }`) replaces the button. Ticks are green, not lime: this is a light surface.
 */
const props = defineProps<{ steps: ChecklistItem[]; title?: string }>()
defineEmits<{ action: [step: ChecklistItem] }>()
const { t, locale } = useI18n()
const progress = computed(() => checklistProgress(props.steps))
const summary = computed(() => t('ui.checklist.progress', { done: formatNumber(progress.value.done, locale.value), total: formatNumber(progress.value.total, locale.value) }))
const stateLabel = (s: ChecklistItem['state']) => t(`ui.checklist.state.${s}`)
</script>

<template>
  <div>
    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
      <h2 v-if="title" class="text-title font-semibold">{{ title }}</h2>
      <p class="text-caption text-muted tabular-nums">{{ summary }}</p>
    </div>
    <div
      class="mt-2.5 h-1.5 overflow-hidden rounded-pill bg-surface-sunken"
      role="progressbar"
      :aria-label="title ?? summary"
      aria-valuemin="0"
      :aria-valuemax="progress.total"
      :aria-valuenow="progress.done"
      :aria-valuetext="summary"
    >
      <span class="block h-full rounded-pill bg-indigo transition-[width] duration-base" :style="{ width: `${progress.total ? (progress.done / progress.total) * 100 : 0}%` }" />
    </div>
    <ol class="mt-3 flex flex-col gap-2">
      <li
        v-for="step in steps"
        :key="step.id"
        class="rounded-card border px-3.5 py-2.5"
        :class="step.id === progress.nextId ? 'border-indigo-soft bg-surface-selected' : 'border-line bg-surface'"
        :aria-current="step.id === progress.nextId ? 'step' : undefined"
      >
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div class="flex min-w-0 items-start gap-3">
            <span
              class="mt-px grid size-5 shrink-0 place-items-center rounded-pill"
              :class="{ done: 'bg-success-bg text-success', pending: 'bg-warning-bg text-warning', todo: step.id === progress.nextId ? 'bg-indigo text-white' : 'border border-line-strong text-muted', blocked: 'border border-line-strong text-muted' }[step.state]"
              aria-hidden="true"
            >
              <UiIcon v-if="step.state === 'done'" name="check" :size="12" :stroke="3" />
              <UiIcon v-else-if="step.state === 'pending'" name="clock" :size="12" />
              <span v-else class="size-1.5 rounded-pill bg-current" />
            </span>
            <div class="min-w-0">
              <p class="font-semibold" :class="{ 'text-muted': step.state === 'done' }">
                {{ step.title }}
                <span class="sr-only">({{ stateLabel(step.state) }})</span>
                <span v-if="step.meta" class="ms-1.5 text-caption font-normal text-muted">{{ step.meta }}</span>
              </p>
              <p v-if="step.body && (step.id === progress.nextId || step.state === 'pending')" class="mt-0.5 text-caption text-muted">{{ step.body }}</p>
            </div>
          </div>
          <div v-if="step.state !== 'done' && (step.actionLabel || $slots.action)" class="shrink-0 ps-8 sm:ps-0">
            <slot name="action" :step="step">
              <UiButton :to="step.to" size="sm" :variant="step.id === progress.nextId ? 'primary' : 'secondary'" :disabled="step.state === 'blocked'" @click="$emit('action', step)">{{ step.actionLabel }}</UiButton>
            </slot>
          </div>
        </div>
      </li>
    </ol>
  </div>
</template>
