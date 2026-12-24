<script setup lang="ts">
import { ATTRIBUTE, blankCondition, CONDITION_FIELDS, fieldRule, needsValue, ORDER_STATUSES } from '../utils/automations'
import type { Condition, TriggerType } from '../utils/flow'

/** One condition: what is looked at, how it compares, and with what. The choices follow the field; ids are picked by name. */
const props = defineProps<{ modelValue: Condition | null | undefined; trigger?: TriggerType | null; disabled?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [c: Condition] }>()
const { t, locale } = useI18n()
const { tags, segments, fields } = useAutomationText()
const { currency, currencyKnown } = useWorkspaceSettings()
const key = (f: string) => f.replace('.', '_')
const rule = computed(() => (props.modelValue ? fieldRule(props.modelValue.field) : null))

const fieldOptions = computed(() => [
  // what this automation can't know is left out: an order's fields without an order, a segment where there are none
  ...Object.keys(CONDITION_FIELDS).filter((f) => f === props.modelValue?.field || ((!f.startsWith('order.') || !!props.trigger?.startsWith('order_')) && (f !== 'message.reply_id' || props.trigger === 'button_reply') && (f !== 'contact.segment' || segments.value.length > 0) && (f !== 'contact.tag' || tags.value.length > 0)))
    .map((f) => ({ value: f, label: t(`automations.fields.${key(f)}`) })),
  ...fields.value.map((f) => ({ value: ATTRIBUTE + f.key, label: f.label })),
])
const opOptions = computed(() => (rule.value?.ops ?? []).map((o) => ({ value: o, label: t(`automations.ops.${o}`) })))
const values = computed(() => {
  switch (rule.value?.kind) {
    case 'language': return ['ar', 'en'].map((v) => ({ value: v, label: t(`automations.values.language.${v}`) }))
    case 'tier': return ['new', 'regular', 'vip'].map((v) => ({ value: v, label: t(`automations.values.tier.${v}`) }))
    case 'payment': return ['cod', 'prepaid'].map((v) => ({ value: v, label: t(`automations.values.payment.${v}`) }))
    case 'status': return ORDER_STATUSES.map((v) => ({ value: v, label: t(`order.status.${v}`) }))
    case 'bool': return [{ value: 'true', label: t('automations.yes') }, { value: 'false', label: t('automations.no') }]
    case 'tag': return tags.value.map((x) => ({ value: x.id, label: x.name }))
    case 'segment': return segments.value.map((x) => ({ value: x.id, label: x.name }))
    default: return null
  }
})
const set = (patch: Partial<Condition>) => props.modelValue && emit('update:modelValue', { ...props.modelValue, ...patch })
const field = computed({ get: () => props.modelValue?.field ?? '', set: (f) => emit('update:modelValue', blankCondition(f)) })
const op = computed({
  get: () => props.modelValue?.op ?? '',
  set: (o) => {
    const c = props.modelValue
    if (!c) return
    const { value, ...rest } = c
    if (!needsValue(o)) return emit('update:modelValue', { ...rest, op: o as Condition['op'] })
    // "one of" holds a list, the others a single value
    set({ op: o as Condition['op'], value: o === 'in' ? (Array.isArray(value) ? value : value ? [value] : []) : Array.isArray(value) ? value[0] ?? '' : value ?? '' })
  },
})
const single = computed({ get: () => String(props.modelValue?.value ?? ''), set: (v) => set({ value: rule.value?.kind === 'bool' ? v === 'true' : v }) })
const several = computed({ get: () => (Array.isArray(props.modelValue?.value) ? (props.modelValue!.value as string[]) : []), set: (v: string[]) => set({ value: v.slice(0, 10) }) })
const list = computed({ get: () => several.value.join(', '), set: (v: string) => set({ value: v.split(/[,،]/).map((x) => x.trim()).filter(Boolean).slice(0, 10) }) })
const typed = ref('')
watch(() => [props.modelValue?.field, props.modelValue?.value, currency.value, currencyKnown.value] as const, ([, v]) => {
  const kind = rule.value?.kind
  if (kind === 'money' && !currencyKnown.value) return void (typed.value = '') // its decimals aren't known yet
  const now = kind === 'money' ? parseMinorUnits(typed.value, undefined, currency.value) : Number.parseInt(toWesternDigits(typed.value), 10)
  if ((kind === 'money' || kind === 'int') && now !== v) typed.value = kind === 'money' ? minorUnitsToInput(Number(v), currency.value) : String(v ?? '')
}, { immediate: true })
function type(v: string) {
  typed.value = v
  const west = toWesternDigits(v).trim()
  const n = rule.value?.kind === 'money' ? parseMinorUnits(west, undefined, currency.value) : /^\d{1,9}$/.test(west) ? Number(west) : null
  set({ value: n ?? '' })
}
</script>

<template>
  <div class="flex flex-col gap-2">
    <UiSelect v-model="field" :label="t('automations.conditions.what')" :options="fieldOptions" :placeholder="t('automations.conditions.pick')" :disabled="disabled" />
    <template v-if="modelValue && rule">
      <UiSelect v-if="opOptions.length > 1" v-model="op" :label="t('automations.conditions.how')" :options="opOptions" :disabled="disabled" />
      <template v-if="needsValue(modelValue.op)">
        <UiMultiSelect v-if="modelValue.op === 'in' && values" v-model="several" :label="t('automations.conditions.value')" :options="values" :disabled="disabled" />
        <UiInput v-else-if="modelValue.op === 'in'" v-model="list" :label="t('automations.conditions.value')" :hint="t('automations.trigger.commas')" :disabled="disabled" dir="auto" />
        <UiSelect v-else-if="values" v-model="single" :label="t('automations.conditions.value')" :options="values" :placeholder="t('automations.conditions.pick')" :disabled="disabled" />
        <UiInput v-else-if="rule.kind === 'int' || rule.kind === 'money'" :model-value="typed" inputmode="decimal" dir="ltr" :label="t('automations.conditions.value')" :suffix="rule.kind === 'money' ? currencyLabel(currency, locale) : undefined" :disabled="disabled || (rule.kind === 'money' && !currencyKnown)" @update:model-value="type" />
        <UiInput v-else v-model="single" :label="t('automations.conditions.value')" :maxlength="200" dir="auto" :disabled="disabled" />
        <CurrencyNotice v-if="rule.kind === 'money'" />
      </template>
    </template>
  </div>
</template>
