<script setup lang="ts">
import { joinWait, MAX_WAIT, splitWait, STEP_LOOK, variablesFor, type WaitUnit } from '../utils/automations'
import { neighbour, type Step } from '../utils/flow'

/** The settings of the chosen step, in the end panel (a sheet on a phone). Changes show on the canvas as they are made. */
const props = defineProps<{ step: Step }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { can } = usePermissions()
const ed = useAutomationEditorContext()
const { flow, editable, stats, checked } = ed
const { tags, people, teams, fields, num } = useAutomationText()
const patch = (p: Partial<Step>) => ed.setStep(props.step.id, p)
const found = computed(() => ed.issuesOf(props.step.id).map((i) => i.code))
const issues = computed(() => (checked.value ? found.value : found.value.filter((c) => c.startsWith('refused') || c === 'permission' || c === 'unreachable' || c === 'variable-unknown' || c === 'variable-unusable' || c === 'text-long')))
const variables = computed(() => variablesFor(flow.value.trigger?.type))
const numbers = computed(() => stats.value?.steps.find((s) => s.step_id === props.step.id) ?? null)
const missing = computed(() => { const p = STEP_LOOK[props.step.type].permission; return !!p && !can(p) })

// a text in Arabic and English; a note is one text
const text = (lang: 'ar' | 'en') => computed({
  get: () => (typeof props.step.text === 'object' ? props.step.text?.[lang] ?? '' : lang === 'ar' ? props.step.text ?? '' : ''),
  set: (v: string) => patch({ text: { ...(typeof props.step.text === 'object' ? props.step.text : {}), [lang]: v } }),
})
const ar = text('ar')
const en = text('en')
const note = computed({ get: () => (typeof props.step.text === 'string' ? props.step.text : ''), set: (v: string) => patch({ text: v }) })

const wait = reactive<{ n: string; unit: WaitUnit }>({ n: '', unit: 'hours' })
watch(() => [props.step.id, props.step.minutes] as const, () => {
  if (props.step.type !== 'wait' || joinWait(Number(toWesternDigits(wait.n)), wait.unit) === props.step.minutes) return
  const w = splitWait(props.step.minutes ?? 60)
  Object.assign(wait, { n: String(w.n), unit: w.unit })
}, { immediate: true })
watch(wait, () => {
  if (props.step.type !== 'wait') return
  const n = Number(toWesternDigits(wait.n).replace(',', '.'))
  const minutes = Number.isFinite(n) && n > 0 ? joinWait(n, wait.unit) : 0
  if (minutes !== props.step.minutes) patch({ minutes })
})
const optional = (label: string, list: { value: string; label: string }[]) => [{ value: '', label }, ...list]
const teamOptions = computed(() => optional(t('automations.panel.noTeam'), teams.value.map((x) => ({ value: x.id, label: x.name }))))
const peopleOptions = computed(() => optional(t('automations.panel.noPerson'), people.value.map((x) => ({ value: x.user_id, label: x.name }))))
const err = (...codes: string[]) => { const c = issues.value.find((i) => codes.includes(i)); return c ? t(`automations.issues.${c}`) : undefined }
</script>

<template>
  <UiEndPanel :title="t(`automations.steps.${step.type}.title`)" @close="emit('close')">
    <template #actions>
      <template v-if="editable">
        <UiButton icon="arrowUp" :label="t('automations.move.stepUp')" variant="ghost" size="sm" :disabled="!neighbour(flow, step.id, 'up')" @click="ed.move(step.id, 'up')" />
        <UiButton icon="arrowDown" :label="t('automations.move.stepDown')" variant="ghost" size="sm" :disabled="!neighbour(flow, step.id, 'down')" @click="ed.move(step.id, 'down')" />
        <UiButton icon="trash" :label="t('automations.remove.action')" variant="ghost" size="sm" data-remove-step @click="ed.remove(step.id)" />
      </template>
    </template>

    <p class="text-caption text-muted">{{ t(`automations.steps.${step.type}.body`) }}</p>
    <UiAlert v-if="missing" tone="warning">{{ t('automations.add.why.permission') }}</UiAlert>
    <UiAlert v-for="c in issues.filter((x) => x.startsWith('refused') || x === 'permission' || x === 'unreachable')" :key="c" tone="danger">{{ t(`automations.issues.${c}`) }}</UiAlert>

    <template v-if="step.type === 'send_text'">
      <VariableText v-model="ar" :label="t('automations.panel.arabic')" dir="rtl" :variables="variables" :maxlength="1024" :disabled="!editable" :error="err('text-empty', 'text-long', 'variable-unknown', 'variable-unusable', 'refused-text')" />
      <VariableText v-model="en" :label="t('automations.panel.english')" :hint="t('automations.panel.languageHint')" dir="ltr" :variables="variables" :maxlength="1024" :disabled="!editable" />
      <UiAlert>{{ t('automations.panel.window') }}</UiAlert>
    </template>
    <TemplateStep v-else-if="step.type === 'send_template'" :key="step.id" :step="step" :variables="variables" :disabled="!editable" :issues="issues" @patch="patch" />

    <div v-else-if="step.type === 'wait'" class="grid grid-cols-2 gap-2">
      <UiInput v-model="wait.n" :label="t('automations.panel.waitFor')" inputmode="decimal" dir="ltr" :disabled="!editable" :error="(step.minutes ?? 0) < 1 || (step.minutes ?? 0) > MAX_WAIT ? t('automations.issues.wait-range') : undefined" />
      <UiSelect v-model="wait.unit" :label="t('automations.panel.unit')" :disabled="!editable" :options="(['minutes', 'hours', 'days'] as const).map((u) => ({ value: u, label: t(`automations.panel.units.${u}`) }))" />
    </div>

    <template v-else-if="step.type === 'branch'">
      <ConditionEditor :model-value="step.condition" :trigger="flow.trigger?.type" :disabled="!editable" @update:model-value="patch({ condition: $event })" />
      <p v-if="err('condition')" class="text-caption text-danger">{{ err('condition') }}</p>
    </template>

    <template v-else-if="step.type === 'tag'">
      <UiSegmented block :label="t('automations.steps.tag.title')" :model-value="step.action ?? 'add'" :options="(['add', 'remove'] as const).map((a) => ({ value: a, label: t(`automations.panel.tag.${a}`), disabled: !editable }))" @update:model-value="patch({ action: $event as 'add' | 'remove' })" />
      <UiSelect :model-value="step.tag_id ?? ''" :label="t('automations.panel.tag.which')" :options="tags.map((x) => ({ value: x.id, label: x.name }))" :placeholder="t('automations.conditions.pick')" :disabled="!editable" :error="err('tag-missing')" @update:model-value="patch({ tag_id: $event })" />
      <p v-if="!tags.length" class="text-caption text-muted">{{ t('automations.panel.tag.none') }} <NuxtLink to="/settings/tags" class="text-indigo hover:underline">{{ t('settingsNav.tags') }}</NuxtLink></p>
    </template>

    <template v-else-if="step.type === 'assign' || step.type === 'handoff'">
      <UiSelect :model-value="step.team_id ?? ''" :label="t('automations.panel.team')" :options="teamOptions" :disabled="!editable" :error="err('assign-missing')" @update:model-value="patch({ team_id: $event || undefined })" />
      <UiSelect :model-value="step.user_id ?? ''" :label="t('automations.panel.person')" :options="peopleOptions" :disabled="!editable" @update:model-value="patch({ user_id: $event || undefined })" />
      <VariableText v-if="step.type === 'handoff'" :model-value="step.note ?? ''" :label="t('automations.panel.handoffNote')" :rows="3" :maxlength="500" :variables="variables" :disabled="!editable" @update:model-value="patch({ note: $event || undefined })" />
    </template>

    <template v-else-if="step.type === 'set_field'">
      <UiSelect :model-value="step.key ?? ''" :label="t('automations.panel.field')" :options="fields.map((f) => ({ value: f.key, label: f.label }))" :placeholder="t('automations.conditions.pick')" :disabled="!editable" :error="err('field-missing')" @update:model-value="patch({ key: $event })" />
      <p v-if="!fields.length" class="text-caption text-muted">{{ t('automations.panel.noFields') }} <NuxtLink to="/settings/custom-fields" class="text-indigo hover:underline">{{ t('settingsNav.customFields') }}</NuxtLink></p>
      <VariableText single :model-value="String(step.value ?? '')" :label="t('automations.panel.fieldValue')" :hint="t('automations.panel.fieldEmpty')" :maxlength="500" :variables="variables" :disabled="!editable" @update:model-value="patch({ value: $event })" />
    </template>
    <VariableText v-else-if="step.type === 'create_note'" v-model="note" :label="t('automations.panel.note')" :maxlength="1000" :variables="variables" :disabled="!editable" :error="err('note-empty', 'text-long', 'variable-unknown', 'variable-unusable')" />
    <template v-else-if="step.type === 'webhook'">
      <UiInput :model-value="step.url ?? ''" type="url" dir="ltr" :label="t('automations.panel.url')" placeholder="https://" :disabled="!editable" :error="err('url', 'refused-url')" autocomplete="off" @update:model-value="patch({ url: $event.trim() })" />
      <p class="text-caption text-muted">{{ t('automations.panel.webhook') }}</p>
    </template>

    <UiEndPanelSection v-if="numbers" :title="t('automations.panel.soFar')">
      <dl class="grid grid-cols-2 gap-y-1.5 text-caption">
        <template v-for="k in (['reached', 'done', 'waiting', 'skipped', 'failed'] as const)" :key="k"><dt class="text-muted">{{ t(`automations.numbers.${k}`) }}</dt><dd class="text-end font-medium" :class="k === 'failed' && numbers.failed ? 'text-danger' : ''">{{ num(numbers[k]) }}</dd></template>
      </dl>
      <ul v-if="Object.keys(numbers.codes).length" class="mt-2 border-t border-line-soft pt-2 text-caption text-muted"><li v-for="(n, code) in numbers.codes" :key="code">{{ t(codeKey(code)) }}: {{ num(n) }}</li></ul>
    </UiEndPanelSection>
  </UiEndPanel>
</template>
