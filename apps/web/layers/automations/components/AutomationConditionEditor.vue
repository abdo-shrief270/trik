<script setup lang="ts">
import { CONDITION_FIELDS, ORDER_STATUSES, TIERS, blankCondition, conditionEditable, conditionField, conditionSpec, withConditionOp, type Condition, type ConditionOp } from '../utils/automations'

/**
 * One condition: a field, how to compare, and a value of the field's kind (a tag, a tier, a number, yes or no…).
 * Used for entry conditions and for a branch. A condition the form does not know (the API has more: segments) is
 * shown as it is stored and kept until the person replaces it.
 */
const props = withDefaults(defineProps<{ modelValue: Condition; legend: string; disabled?: boolean; error?: string }>(), { disabled: false, error: undefined })
const emit = defineEmits<{ 'update:modelValue': [value: Condition] }>()
const { t } = useI18n()
const refs = useAutomationRefs()
const text = useAutomationText()

const c = computed(() => props.modelValue)
const editable = computed(() => conditionEditable(c.value))
const spec = computed(() => conditionSpec(c.value.field))
const parts = computed(() => conditionField(c.value.field))
const set = (next: Condition) => emit('update:modelValue', next)

const field = computed({ get: () => parts.value.base, set: (base: string) => set(blankCondition(base)) })
const fieldOptions = computed(() => CONDITION_FIELDS.map((f) => ({ value: f.field, label: t(`automations.condition.field.${f.field.replace('.', '_')}`) })))
const op = computed({ get: () => c.value.op as string, set: (o: string) => set(withConditionOp(c.value, o as ConditionOp)) })
const opOptions = computed(() => (spec.value?.ops ?? []).map((o) => ({ value: o, label: t(`automations.condition.op.${o}`) })))
const needsValue = computed(() => c.value.op !== 'exists' && c.value.op !== 'not_exists')
const many = computed(() => c.value.op === 'in')

const attribute = computed({ get: () => parts.value.key, set: (key: string) => set({ ...c.value, field: `contact.attribute.${key.trim().toLowerCase()}` }) })
const attributeOptions = computed(() => {
  const known = refs.fields.value.map((f) => ({ value: f.key, label: f.label }))
  return parts.value.key && !known.some((k) => k.value === parts.value.key) ? [...known, { value: parts.value.key, label: parts.value.key }] : known
})

// one value
const str = computed({ get: () => (typeof c.value.value === 'string' ? c.value.value : ''), set: (v: string) => set({ ...c.value, value: v }) })
const bool = computed({ get: () => (c.value.value === false ? 'no' : 'yes'), set: (v: string) => set({ ...c.value, value: v === 'yes' }) })
const count = computed({
  get: () => (typeof c.value.value === 'number' ? String(c.value.value) : ''),
  set: (v: string) => set({ ...c.value, value: /^\d{1,9}$/.test(v.trim()) ? Number(v.trim()) : v }),
})
const money = computed({
  get: () => (typeof c.value.value === 'number' ? minorUnitsToInput(c.value.value) : typeof c.value.value === 'string' ? c.value.value : ''),
  set: (v: string) => set({ ...c.value, value: parseMinorUnits(v) ?? v }),
})
// several values (`in`)
const list = computed({ get: () => (Array.isArray(c.value.value) ? c.value.value.filter((v): v is string => typeof v === 'string') : []), set: (v: string[]) => set({ ...c.value, value: v }) })
const listText = computed({ get: () => list.value.join(', '), set: (v: string) => (list.value = v.split(',').map((s) => s.trim()).filter(Boolean).slice(0, 10)) })

const tagOptions = computed(() => {
  const known = refs.tags.value.map((tag) => ({ value: tag.id, label: tag.name }))
  return str.value && !known.some((k) => k.value === str.value) ? [...known, { value: str.value, label: t('automations.unknown.tag') }] : known
})
const choices = computed(() => {
  switch (spec.value?.kind) {
    case 'language': return (['ar', 'en'] as const).map((v) => ({ value: v as string, label: t(`automations.language.${v}`) }))
    case 'tier': return TIERS.map((v) => ({ value: v as string, label: t(`customers.tier.${v}`) }))
    case 'status': return ORDER_STATUSES.map((v) => ({ value: v as string, label: t(`order.status.${v}`) }))
    case 'payment': return (['cod', 'prepaid'] as const).map((v) => ({ value: v as string, label: t(`automations.payment.${v}`) }))
    default: return []
  }
})
</script>

<template>
  <fieldset class="flex min-w-0 flex-col gap-2.5" :disabled="disabled">
    <legend class="sr-only">{{ legend }}</legend>
    <template v-if="editable">
      <UiSelect v-model="field" :label="t('automations.condition.fieldLabel')" :options="fieldOptions" :disabled="disabled" />
      <template v-if="spec?.kind === 'attribute'">
        <UiSelect v-if="attributeOptions.length" v-model="attribute" :label="t('automations.condition.attribute')" :options="attributeOptions" :placeholder="t('automations.choose')" :disabled="disabled" />
        <UiInput v-else v-model="attribute" :label="t('automations.condition.attribute')" :hint="t('automations.condition.attributeHint')" dir="ltr" :disabled="disabled" />
      </template>
      <UiSelect v-if="opOptions.length > 1" v-model="op" :label="t('automations.condition.opLabel')" :options="opOptions" :disabled="disabled" />
      <template v-if="needsValue">
        <UiMultiSelect v-if="many && spec?.kind === 'status'" v-model="list" :label="t('automations.condition.valueLabel')" :options="choices" :disabled="disabled" />
        <UiInput v-else-if="many" v-model="listText" :label="t('automations.condition.valueLabel')" :hint="t('automations.condition.listHint')" dir="auto" :disabled="disabled" />
        <UiSelect v-else-if="spec?.kind === 'tag'" v-model="str" :label="t('automations.field.tag')" :options="tagOptions" :placeholder="t('automations.choose')" :hint="refs.tags.value.length ? undefined : t('automations.field.tagsHidden')" :disabled="disabled" />
        <UiSelect v-else-if="spec?.kind === 'bool'" v-model="bool" :label="t('automations.condition.valueLabel')" :options="[{ value: 'yes', label: t('automations.yes') }, { value: 'no', label: t('automations.no') }]" :disabled="disabled" />
        <UiSelect v-else-if="choices.length" v-model="str" :label="t('automations.condition.valueLabel')" :options="choices" :disabled="disabled" />
        <UiInput v-else-if="spec?.kind === 'int'" v-model="count" :label="t('automations.condition.valueLabel')" inputmode="numeric" dir="ltr" :disabled="disabled" />
        <UiInput v-else-if="spec?.kind === 'money'" v-model="money" :label="t('automations.condition.amount')" inputmode="decimal" dir="ltr" :disabled="disabled" />
        <UiInput v-else v-model="str" :label="t('automations.condition.valueLabel')" dir="auto" :disabled="disabled" />
      </template>
    </template>
    <div v-else class="rounded-control border border-line bg-surface-sunken px-3 py-2 text-caption">
      <p class="font-medium" dir="ltr">{{ text.condition(c) }}</p>
      <p class="mt-1 text-muted">{{ t('automations.condition.unknown') }}</p>
      <UiButton v-if="!disabled" class="mt-2" size="sm" variant="secondary" @click="set(blankCondition())">{{ t('automations.condition.replace') }}</UiButton>
    </div>
    <p v-if="error" class="text-caption text-danger">{{ error }}</p>
  </fieldset>
</template>
