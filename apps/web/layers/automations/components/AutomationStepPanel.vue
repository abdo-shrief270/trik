<script setup lang="ts">
import { isApproved, variableCount } from '../../inbox/utils/templates'
import { LIMITS, endsRun, issueFor, joinWait, nextChoice, splitWait, stepPermission, unknownVariables, withNext, type FieldIssue, type Step, type WaitUnit } from '../utils/automations'

/**
 * The settings of one step, by its type, exactly the fields the API takes. Every change is emitted as a new step;
 * the page keeps the draft. `disabled` shows the same form read-only (a member who may view but not manage, an
 * archived automation).
 */
const props = withDefaults(defineProps<{ step: Step; steps: Step[]; issues?: FieldIssue[]; disabled?: boolean }>(), { issues: () => [], disabled: false })
const emit = defineEmits<{ update: [step: Step] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const refs = useAutomationRefs()
const text = useAutomationText()

const set = (patch: Partial<Step>) => emit('update', { ...props.step, ...patch })
const err = (field: string) => {
  const issue = issueFor(props.issues, 'step', field, props.step.id)
  return issue ? t(`automations.issue.${issue.key}`) : undefined
}
const whole = computed(() => {
  const issue = props.issues.find((i) => i.scope === 'step' && i.stepId === props.step.id && i.field === '')
  return issue ? t(`automations.issue.${issue.key}`) : null
})
const needs = computed(() => {
  const permission = stepPermission(props.step.type)
  return permission && !can(permission) ? permission : null
})

// ---- texts -------------------------------------------------------------------------------------------------
type Lang = 'ar' | 'en'
const texts = computed(() => (props.step.text && typeof props.step.text === 'object' ? props.step.text : { ar: '', en: '' }))
const lastField = ref<string>('ar')
const setText = (lang: Lang, value: string) => set({ text: { ...texts.value, [lang]: value } })
const plain = computed({ get: () => (typeof props.step.text === 'string' ? props.step.text : ''), set: (v: string) => set({ text: v }) })
const badVariables = (v: string | undefined) => {
  const bad = unknownVariables(v ?? '')
  return bad.length ? t('automations.issue.variables', { names: bad.map((b) => `{{${b}}}`).join(' ') }) : undefined
}
/** Puts a variable at the end of the field last used (a text in a language, a template value, the note, the field's value). */
function insert(variable: string) {
  const token = `{{${variable}}}`
  const join = (v: string | undefined) => (v && !/\s$/.test(v) ? `${v} ${token}` : `${v ?? ''}${token}`)
  const s = props.step
  if (s.type === 'send_text') setText(lastField.value === 'en' ? 'en' : 'ar', join(texts.value[lastField.value === 'en' ? 'en' : 'ar']))
  else if (s.type === 'send_template') {
    const index = Number(lastField.value)
    const list = [...params.value]
    if (Number.isInteger(index) && index < list.length) { list[index] = join(list[index]); setParams(list) }
  } else if (s.type === 'create_note') plain.value = join(plain.value)
  else if (s.type === 'set_field') set({ value: join(typeof s.value === 'string' ? s.value : '') })
}

// ---- template ----------------------------------------------------------------------------------------------
const numberId = computed({ get: () => props.step.number_id ?? '', set: (v: string) => set({ number_id: v || undefined }) })
const numberOptions = computed(() => [
  { value: '', label: t('automations.field.numberAuto') },
  ...refs.numbers.value.filter((n) => n.id).map((n) => ({ value: n.id!, label: n.label || (n.display_phone_number ? formatPhone(n.display_phone_number) : n.verified_name || n.id!) })),
  ...(numberId.value && !refs.numbers.value.some((n) => n.id === numberId.value) ? [{ value: numberId.value, label: t('automations.unknown.number') }] : []),
])
const templateNumber = computed(() => refs.numberFor(props.step.number_id))
watch([templateNumber, () => props.step.type], ([number, type]) => { if (type === 'send_template' && number) void refs.loadTemplates(number) }, { immediate: true })
const available = computed(() => (refs.templates.value[templateNumber.value] ?? []).filter((x) => isApproved(x) && /^(MARKETING|UTILITY)$/i.test(x.category ?? '') && x.name && x.language))
const templateKey = computed({
  get: () => (props.step.template?.name ? `${props.step.template.name}|${props.step.template.language ?? ''}` : ''),
  set: (key: string) => {
    const [name = '', language = ''] = key.split('|')
    const chosen = available.value.find((x) => x.name === name && x.language === language)
    const count = chosen ? variableCount(bodyOf(chosen)) : 'named'
    const old = props.step.template?.params ?? []
    set({ template: { name, language, params: typeof count === 'number' ? Array.from({ length: Math.min(count, LIMITS.params) }, (_, i) => old[i] ?? '') : old } })
  },
})
const bodyOf = (x: { components?: Record<string, unknown>[] }) => {
  const body = (x.components ?? []).find((c) => String(c.type).toUpperCase() === 'BODY')?.text
  return typeof body === 'string' ? body : ''
}
const chosenTemplate = computed(() => available.value.find((x) => x.name === props.step.template?.name && x.language === props.step.template?.language) ?? null)
const templateOptions = computed(() => {
  const list = available.value.map((x) => ({ value: `${x.name}|${x.language}`, label: `${x.name} · ${x.language}` }))
  return templateKey.value && !chosenTemplate.value ? [...list, { value: templateKey.value, label: `${props.step.template?.name} · ${props.step.template?.language}` }] : list
})
const templateLoaded = computed(() => !!templateNumber.value && refs.templates.value[templateNumber.value] !== undefined)
const params = computed(() => props.step.template?.params ?? [])
const setParams = (list: string[]) => set({ template: { name: props.step.template?.name ?? '', language: props.step.template?.language ?? 'ar', params: list } })
const setParam = (i: number, v: string) => setParams(params.value.map((p, n) => (n === i ? v : p)))

// ---- wait --------------------------------------------------------------------------------------------------
const waitParts = computed(() => splitWait(props.step.minutes))
const unit = ref<WaitUnit>(waitParts.value.unit)
watch(() => props.step.id, () => { unit.value = waitParts.value.unit })
const amount = computed({
  get: () => {
    const m = props.step.minutes ?? 0
    const per = unit.value === 'days' ? 1440 : unit.value === 'hours' ? 60 : 1
    return m % per === 0 ? String(m / per) : String(waitParts.value.amount)
  },
  set: (v: string) => { if (/^\d{1,6}$/.test(v.trim())) set({ minutes: joinWait(Number(v.trim()), unit.value) }) },
})
const unitModel = computed({ get: () => unit.value as string, set: (u: string) => { const n = Number(amount.value) || 1; unit.value = u as WaitUnit; set({ minutes: joinWait(n, unit.value) }) } })
const unitOptions = computed(() => (['minutes', 'hours', 'days'] as const).map((u) => ({ value: u as string, label: t(`automations.units.${u}.label`) })))

// ---- where it goes ------------------------------------------------------------------------------------------
const others = computed(() => props.steps.filter((s) => s.id !== props.step.id).map((s) => ({ value: s.id, label: `${formatNumber(props.steps.indexOf(s) + 1, locale.value)}. ${text.stepTitle(s)}` })))
const next = computed({ get: () => nextChoice(props.step), set: (v: string) => emit('update', withNext(props.step, v)) })
const nextOptions = computed(() => [{ value: '', label: t('automations.flow.following') }, { value: 'end', label: t('automations.flow.end') }, ...others.value, ...missing(props.step.next)])
const branchOptions = computed(() => [{ value: 'end', label: t('automations.flow.end') }, ...others.value])
const missing = (id: string | null | undefined) => (typeof id === 'string' && !props.steps.some((s) => s.id === id) ? [{ value: id, label: t('automations.flow.missing') }] : [])
const branchTo = (key: 'then' | 'else') => computed({ get: () => props.step[key] ?? 'end', set: (v: string) => set({ [key]: v === 'end' ? null : v }) })
const thenTo = branchTo('then')
const elseTo = branchTo('else')

// ---- people, tags, fields ------------------------------------------------------------------------------------
const withSaved = (list: { value: string; label: string }[], saved: string | undefined, label: string) => (saved && !list.some((o) => o.value === saved) ? [...list, { value: saved, label }] : list)
const tagId = computed({ get: () => props.step.tag_id ?? '', set: (v: string) => set({ tag_id: v }) })
const tagOptions = computed(() => withSaved(refs.tags.value.map((x) => ({ value: x.id, label: x.name })), props.step.tag_id, t('automations.unknown.tag')))
const action = computed({ get: () => props.step.action ?? 'add', set: (v: string) => set({ action: v === 'remove' ? 'remove' : 'add' }) })
const userId = computed({ get: () => props.step.user_id ?? '', set: (v: string) => set({ user_id: v || undefined }) })
const userOptions = computed(() => [{ value: '', label: t('automations.field.nobody') }, ...withSaved(refs.members.value.map((m) => ({ value: m.user_id, label: m.name })), props.step.user_id, t('automations.unknown.person'))])
const teamId = computed({ get: () => props.step.team_id ?? '', set: (v: string) => set({ team_id: v || undefined }) })
const teamOptions = computed(() => [{ value: '', label: t('automations.field.noTeam') }, ...withSaved(refs.teams.value.map((x) => ({ value: x.id, label: x.name })), props.step.team_id, t('automations.unknown.team'))])
const note = computed({ get: () => props.step.note ?? '', set: (v: string) => set({ note: v }) })
const fieldKey = computed({ get: () => props.step.key ?? '', set: (v: string) => set({ key: v.trim().toLowerCase() }) })
const fieldOptions = computed(() => withSaved(refs.fields.value.map((f) => ({ value: f.key, label: f.label })), props.step.key, props.step.key ?? ''))
const fieldValue = computed({ get: () => (typeof props.step.value === 'string' ? props.step.value : ''), set: (v: string) => set({ value: v }) })
const url = computed({ get: () => props.step.url ?? '', set: (v: string) => set({ url: v }) })
</script>

<template>
  <div class="flex flex-col gap-3.5" :data-step-panel="step.type">
    <p class="text-caption text-muted">{{ t(`automations.step.${step.type}.about`) }}</p>
    <UiAlert v-if="whole" tone="danger">{{ whole }}</UiAlert>
    <UiAlert v-if="needs" tone="warning">{{ t('automations.ceiling', { permission: needs }) }}</UiAlert>

    <template v-if="step.type === 'send_text'">
      <UiTextarea :model-value="texts.ar ?? ''" :label="t('automations.field.textAr')" dir="rtl" :rows="4" :maxlength="LIMITS.text" :disabled="disabled" :error="err('text.ar') ?? badVariables(texts.ar) ?? (texts.en?.trim() ? undefined : err('text'))" @update:model-value="setText('ar', $event)" @focusin="lastField = 'ar'" />
      <UiTextarea :model-value="texts.en ?? ''" :label="t('automations.field.textEn')" dir="ltr" :rows="4" :maxlength="LIMITS.text" :disabled="disabled" :error="err('text.en') ?? badVariables(texts.en)" :hint="t('automations.field.textHint')" @update:model-value="setText('en', $event)" @focusin="lastField = 'en'" />
      <AutomationVariables :disabled="disabled" @pick="insert" />
      <UiSelect v-model="numberId" :label="t('automations.field.number')" :options="numberOptions" :error="err('number_id')" :disabled="disabled" />
      <UiAlert tone="info">{{ t('automations.step.send_text.window') }}</UiAlert>
    </template>

    <template v-else-if="step.type === 'send_template'">
      <UiSelect v-model="numberId" :label="t('automations.field.number')" :options="numberOptions" :error="err('number_id')" :disabled="disabled" />
      <UiSelect v-model="templateKey" :label="t('automations.field.template')" :options="templateOptions" :placeholder="t('automations.choose')" :error="err('template')" :hint="!templateNumber ? t('automations.field.noNumber') : templateLoaded && !available.length ? t('automations.field.noTemplates') : templateKey && templateLoaded && !chosenTemplate ? t('automations.field.templateMissing') : undefined" :disabled="disabled" />
      <div v-if="chosenTemplate" class="rounded-control border border-line bg-surface-sunken px-3 py-2 text-caption whitespace-pre-line" dir="auto">{{ bodyOf(chosenTemplate) }}</div>
      <fieldset v-if="params.length || !chosenTemplate" class="flex flex-col gap-2.5">
        <legend class="mb-1 text-body font-medium">{{ t('automations.field.params') }}</legend>
        <div v-for="(p, i) in params" :key="i" class="flex items-end gap-1.5">
          <UiInput class="min-w-0 flex-1" :model-value="p" :label="t('automations.field.param', { n: formatNumber(i + 1, locale) })" dir="auto" :disabled="disabled" :error="err(`template.params.${i}`) ?? badVariables(p)" @update:model-value="setParam(i, $event)" @focusin="lastField = String(i)" />
          <UiButton v-if="!disabled && !chosenTemplate" icon="trash" variant="ghost" size="sm" :label="t('automations.field.paramRemove', { n: formatNumber(i + 1, locale) })" @click="setParams(params.filter((_, n) => n !== i))" />
        </div>
        <UiButton v-if="!disabled && !chosenTemplate && params.length < LIMITS.params" size="sm" variant="secondary" class="self-start" @click="setParams([...params, ''])"><UiIcon name="plus" :size="14" />{{ t('automations.field.paramAdd') }}</UiButton>
        <p v-if="err('template.params')" class="text-caption text-danger">{{ err('template.params') }}</p>
      </fieldset>
      <AutomationVariables v-if="params.length" :disabled="disabled" @pick="insert" />
      <p class="text-caption text-muted">{{ t('automations.step.send_template.note') }}</p>
    </template>

    <template v-else-if="step.type === 'wait'">
      <div class="grid grid-cols-2 gap-2.5">
        <UiInput v-model="amount" :label="t('automations.field.waitFor')" inputmode="numeric" dir="ltr" :error="err('minutes')" :disabled="disabled" />
        <UiSelect v-model="unitModel" :label="t('automations.field.unit')" :options="unitOptions" :disabled="disabled" />
      </div>
      <p class="text-caption text-muted">{{ t('automations.step.wait.limits') }}</p>
    </template>

    <template v-else-if="step.type === 'branch'">
      <AutomationConditionEditor :model-value="step.condition ?? { field: '', op: 'eq' }" :legend="t('automations.field.condition')" :disabled="disabled" :error="err('condition')" @update:model-value="set({ condition: $event })" />
      <UiSelect v-model="thenTo" :label="t('automations.field.then')" :options="[...branchOptions, ...missing(step.then)]" :error="err('then')" :disabled="disabled" />
      <UiSelect v-model="elseTo" :label="t('automations.field.else')" :options="[...branchOptions, ...missing(step.else)]" :error="err('else')" :disabled="disabled" />
    </template>

    <template v-else-if="step.type === 'tag'">
      <UiSegmented v-model="action" :label="t('automations.field.tagAction')" block :options="[{ value: 'add', label: t('automations.field.tagAdd'), disabled }, { value: 'remove', label: t('automations.field.tagRemove'), disabled }]" />
      <UiSelect v-model="tagId" :label="t('automations.field.tag')" :options="tagOptions" :placeholder="t('automations.choose')" :error="err('tag_id')" :hint="refs.tags.value.length ? undefined : t('automations.field.tagsHidden')" :disabled="disabled" />
    </template>

    <template v-else-if="step.type === 'assign' || step.type === 'handoff'">
      <UiSelect v-model="userId" :label="t('automations.field.person')" :options="userOptions" :error="err('user_id')" :disabled="disabled" />
      <UiSelect v-model="teamId" :label="t('automations.field.team')" :options="teamOptions" :error="err('team_id')" :disabled="disabled" />
      <UiTextarea v-if="step.type === 'handoff'" v-model="note" :label="t('automations.field.handoffNote')" :hint="t('automations.field.handoffNoteHint')" :rows="3" :maxlength="LIMITS.note" dir="auto" :error="err('note')" :disabled="disabled" />
    </template>

    <template v-else-if="step.type === 'set_field'">
      <UiSelect v-if="refs.fields.value.length" v-model="fieldKey" :label="t('automations.field.customField')" :options="fieldOptions" :placeholder="t('automations.choose')" :error="err('key')" :disabled="disabled" />
      <UiInput v-else v-model="fieldKey" :label="t('automations.field.customFieldKey')" :hint="t('automations.field.fieldsHidden')" dir="ltr" :error="err('key')" :disabled="disabled" />
      <UiInput v-model="fieldValue" :label="t('automations.field.value')" :hint="t('automations.field.valueHint')" dir="auto" :error="err('value') ?? badVariables(fieldValue)" :disabled="disabled" @focusin="lastField = 'value'" />
      <AutomationVariables :disabled="disabled" @pick="insert" />
    </template>

    <template v-else-if="step.type === 'create_note'">
      <UiTextarea v-model="plain" :label="t('automations.field.note')" :rows="4" :maxlength="LIMITS.noteText" dir="auto" :error="err('text') ?? badVariables(plain)" :disabled="disabled" />
      <AutomationVariables :disabled="disabled" @pick="insert" />
    </template>

    <template v-else-if="step.type === 'webhook'">
      <UiInput v-model="url" type="url" :label="t('automations.field.url')" placeholder="https://" dir="ltr" :hint="t('automations.field.urlHint')" :error="err('url')" :disabled="disabled" />
      <UiAlert :tone="can('contacts.pii.view') ? 'warning' : 'info'">{{ t(can('contacts.pii.view') ? 'automations.step.webhook.phone' : 'automations.step.webhook.noPhone') }}</UiAlert>
    </template>

    <UiSelect v-if="step.type !== 'branch' && !endsRun(step.type)" v-model="next" :label="t('automations.field.next')" :options="nextOptions" :error="err('next')" :disabled="disabled" />
    <p v-else-if="endsRun(step.type)" class="text-caption text-muted">{{ t('automations.flow.endsHere') }}</p>
  </div>
</template>
