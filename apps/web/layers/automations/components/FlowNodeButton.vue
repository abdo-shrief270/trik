<script setup lang="ts">
import { STEP_LOOK, triggerIcon } from '../utils/automations'
import { neighbour, type Step } from '../utils/flow'

/**
 * One step (or the start) on the builder's canvas: what it does, how many customers reached it, and what is wrong with it.
 * A button: Enter opens its settings in the end panel; the arrows go to the step above or below; Alt+arrows move it;
 * Delete removes it.
 */
const props = defineProps<{ step?: Step }>()
const { t } = useI18n()
const ed = useAutomationEditorContext()
const { flow, selected, stats, editable, checked } = ed
const { triggerTitle, triggerDetail, stepTitle, stepDetail, num } = useAutomationText()
const id = computed(() => props.step?.id ?? 'trigger')
const look = computed(() => (props.step ? STEP_LOOK[props.step.type] : { icon: triggerIcon(flow.value.trigger?.type), tone: 'bg-indigo-soft text-indigo-strong' }))
const title = computed(() => (props.step ? stepTitle(props.step) : triggerTitle(flow.value.trigger)))
const detail = computed(() => (props.step ? stepDetail(props.step) : triggerDetail(flow.value.trigger)))
const conditions = computed(() => (props.step ? 0 : flow.value.conditions.length))
const reached = computed(() => {
  if (!stats.value) return null
  if (!props.step) return Object.values(stats.value.runs).reduce((n, x) => n + x, 0)
  return stats.value.steps.find((s) => s.step_id === props.step!.id)?.reached ?? null
})
// a new step is not called wrong while it is being filled in: only once publishing was tried, or the API refused it
const issues = computed(() => (checked.value || !props.step ? ed.issuesOf(id.value) : ed.issuesOf(id.value).filter((i) => i.code.startsWith('refused') || i.code === 'permission' || i.code === 'unreachable')))

async function focus(target: string) {
  await nextTick()
  document.querySelector<HTMLElement>(`[data-flow-node="${target}"]`)?.focus()
}
function onKey(e: KeyboardEvent) {
  const nodes = [...document.querySelectorAll<HTMLElement>('[data-flow-node]')]
  const at = nodes.indexOf(e.currentTarget as HTMLElement)
  if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
    e.preventDefault()
    const dir = e.key === 'ArrowUp' ? 'up' : 'down'
    if (!e.altKey) return nodes[at + (dir === 'up' ? -1 : 1)]?.focus()
    if (props.step && editable.value && neighbour(flow.value, props.step.id, dir)) { ed.move(props.step.id, dir); void focus(props.step.id) }
  } else if (e.key === 'Home' || e.key === 'End') {
    e.preventDefault()
    nodes.at(e.key === 'Home' ? 0 : -1)?.focus()
  } else if ((e.key === 'Delete' || e.key === 'Backspace') && props.step && editable.value) {
    e.preventDefault()
    const near = nodes[at - 1]?.dataset.flowNode ?? 'trigger'
    void ed.remove(props.step.id).then((gone) => { if (gone) void focus(near) })
  }
}
</script>

<template>
  <button
    type="button" :data-flow-node="id" class="flex w-full items-start gap-3 rounded-card border bg-surface p-3 text-start transition-colors duration-fast hover:bg-surface-hover"
    :class="selected === id ? 'border-indigo bg-surface-selected shadow-[inset_0_0_0_1px_var(--trik-color-indigo)]' : issues.length ? 'border-danger' : 'border-line'"
    :aria-pressed="selected === id" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown Delete" @click="selected = id" @keydown="onKey"
  >
    <span class="grid size-8 shrink-0 place-items-center rounded-control" :class="look.tone"><UiIcon :name="look.icon" :size="16" /></span>
    <span class="min-w-0 flex-1">
      <span class="block font-semibold break-words" dir="auto">{{ title }}</span>
      <span v-if="detail" class="line-clamp-2 text-caption break-words text-muted" dir="auto">{{ detail }}</span>
      <span v-if="conditions" class="mt-1 block"><UiChip>{{ t('automations.conditions.count', { n: num(conditions) }, conditions) }}</UiChip></span>
      <span v-for="i in issues" :key="i.code" class="mt-1 flex items-start gap-1 text-caption text-danger"><UiIcon name="alert" :size="14" class="mt-0.5" />{{ t(`automations.issues.${i.code}`) }}</span>
    </span>
    <span v-if="reached !== null" class="shrink-0 text-caption text-muted">{{ t('automations.reached', { n: num(reached) }, reached) }}</span>
    <UiIcon name="chevronRight" :size="16" class="mt-2 text-muted md:hidden" />
  </button>
</template>
