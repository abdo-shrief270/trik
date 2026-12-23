<script setup lang="ts">
import { STEP_LOOK } from '../utils/automations'
import { canInsert, MAX_STEPS, STEP_TYPES, type Slot, type StepType } from '../utils/flow'

/** "Add a step": every kind with what it does. One that can't go there, or that this member may not publish, says why. */
const slot = defineModel<Slot | null>({ default: null })
const { t } = useI18n()
const { can } = usePermissions()
const ed = useAutomationEditorContext()
const open = computed({ get: () => !!slot.value, set: (o) => { if (!o) slot.value = null } })
const kinds = computed(() => STEP_TYPES.map((type) => {
  const needs = STEP_LOOK[type].permission
  const why = ed.flow.value.steps.length >= MAX_STEPS ? 'full' : needs && !can(needs) ? 'permission' : slot.value && !canInsert(ed.flow.value, slot.value, type) ? 'middle' : null
  return { type, why }
}))
async function pick(type: StepType) {
  const at = slot.value
  if (!at) return
  slot.value = null
  const id = ed.add(at, type)
  await nextTick()
  document.querySelector<HTMLElement>(`[data-flow-node="${id}"]`)?.focus()
}
</script>

<template>
  <UiSheet v-model="open" desktop="modal" :title="t('automations.add.title')">
    <ul class="grid gap-1 md:grid-cols-2">
      <li v-for="k in kinds" :key="k.type">
        <button type="button" class="flex w-full items-start gap-3 rounded-control px-2.5 py-2 text-start hover:bg-surface-hover disabled:cursor-not-allowed disabled:opacity-55" :disabled="!!k.why" :data-step-kind="k.type" @click="pick(k.type)">
          <span class="grid size-8 shrink-0 place-items-center rounded-control" :class="STEP_LOOK[k.type].tone"><UiIcon :name="STEP_LOOK[k.type].icon" :size="16" /></span>
          <span class="min-w-0"><span class="block font-medium">{{ t(`automations.steps.${k.type}.title`) }}</span><span class="block text-caption text-muted">{{ k.why ? t(`automations.add.why.${k.why}`) : t(`automations.steps.${k.type}.body`) }}</span></span>
        </button>
      </li>
    </ul>
  </UiSheet>
</template>
