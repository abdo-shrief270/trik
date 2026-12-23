<script setup lang="ts">
import { ATTRIBUTE, FIELDS, attributeOf, fieldKey, kindOf, needsValue, opsFor, SEGMENT_EDITOR, type DraftRule } from '../utils/segments'

/**
 * One rule of a segment: field, operator, value and a remove button in a row. On a phone (W13-M) it is one sentence;
 * a press opens its three controls. A rule that is not finished yet stays open.
 */
const props = defineProps<{ rule: DraftRule; joiner: string }>()
const editor = inject(SEGMENT_EDITOR)!
const { t, locale } = useI18n()
const wide = useBreakpoint('md')
const { currency } = useWorkspaceSettings()
const { tags } = useInboxTags()
const governorates = useGovernorates()

const problem = computed(() => editor.problems[props.rule.id])
const open = ref(!!problem.value)
const fields = computed(() => [
  ...FIELDS.map((f) => ({ value: f.field, label: t(`crm.segments.field.${fieldKey(f.field)}`) })),
  ...editor.attributes.map((a) => ({ value: `${ATTRIBUTE}${a.key}`, label: a.label })),
  // a custom field that was removed since, or a rule from a newer Trik
  ...(kindOf(props.rule.field) && (!props.rule.field.startsWith(ATTRIBUTE) || attributeOf(props.rule.field, editor.attributes)) ? [] : [{ value: props.rule.field, label: t('crm.segments.unknownField') }]),
])
const ops = computed(() => {
  const list = opsFor(props.rule.field, editor.attributes)
  return (list.includes(props.rule.op) ? list : [...list, props.rule.op]).filter(Boolean).map((value) => ({ value, label: t(`crm.segments.op.${value}`) }))
})
const field = computed({ get: () => props.rule.field, set: (v: string) => editor.setField(props.rule.id, v) })
const op = computed({ get: () => props.rule.op, set: (v: string) => editor.change(props.rule.id, { op: v }) })
const fieldLabel = computed(() => fields.value.find((f) => f.value === props.rule.field)?.label ?? props.rule.field)

const join = (list: string[]) => list.join(t('customers.listJoin'))
const valueLabel = computed(() => {
  const { value, list, op: operator, field: name } = props.rule
  if (!needsValue(operator)) return ''
  switch (kindOf(name)) {
    case 'tiers': return join(list.map((x) => t(`customers.tier.${x}`)))
    case 'governorates': return join(list.map((x) => governorates.nameOf(x) ?? x))
    case 'bool': return t(value === 'true' ? 'crm.segments.yes' : 'crm.segments.no')
    case 'language': return value ? t(`customers.profile.languages.${value}`) : ''
    case 'consent': return value ? t(`consent.status.${value}`) : ''
    case 'flag': return value ? t(`customers.filter.flagIs.${value}`) : ''
    case 'tag': return tags.value.find((x) => x.id === value)?.name ?? (value ? t('crm.segments.tagGone') : '')
    case 'days': return value ? `${value} ${t('crm.segments.days')}` : ''
    case 'money': { const amount = parseMinorUnits(value, 100_000_000_000, currency.value); return amount === null ? value : formatMoney({ amount, currency: currency.value }, locale.value) }
    default: return value
  }
})
</script>

<template>
  <div v-if="wide" :data-rule="rule.field">
    <div class="flex items-start gap-2">
      <span class="w-10 shrink-0 pt-2 text-end text-caption text-muted">{{ joiner }}</span>
      <div class="grid min-w-0 flex-1 grid-cols-[minmax(0,1.45fr)_minmax(0,1.1fr)_minmax(0,1.1fr)] gap-1.5">
        <UiSelect v-model="field" :label="t('crm.segments.about')" hide-label :options="fields" :disabled="editor.readonly" />
        <UiSelect v-model="op" :label="t('crm.segments.operator')" hide-label :options="ops" :disabled="editor.readonly" />
        <SegmentValue :rule="rule" :attributes="editor.attributes" :disabled="editor.readonly" @change="editor.change(rule.id, $event)" />
      </div>
      <UiButton v-if="!editor.readonly" class="mt-1" icon="x" size="sm" variant="ghost" :label="t('crm.segments.removeRule', { rule: fieldLabel })" @click="editor.remove(rule.id)" />
    </div>
    <p v-if="problem && (rule.value || rule.list.length || problem === 'unknown')" class="ms-12 mt-1 text-caption text-danger">{{ t(`crm.segments.problem.${problem}`) }}</p>
  </div>
  <div v-else class="rounded-card border border-line bg-surface" :data-rule="rule.field">
    <div class="flex items-center gap-1 ps-3">
      <button type="button" class="flex min-h-11 min-w-0 flex-1 items-center gap-2.5 py-2 text-start" :aria-expanded="open" @click="open = !open">
        <span class="shrink-0 text-caption text-muted">{{ joiner }}</span>
        <span class="min-w-0 flex-1 break-words"><span class="font-medium">{{ fieldLabel }}</span> {{ t(`crm.segments.op.${rule.op}`) }} <bdi class="font-medium">{{ valueLabel }}</bdi><span v-if="problem && !open" class="block text-caption text-danger">{{ t(`crm.segments.problem.${problem}`) }}</span></span>
        <UiIcon :name="open ? 'chevronUp' : 'chevronDown'" :size="14" class="shrink-0 text-muted" />
      </button>
      <UiButton v-if="!editor.readonly" icon="x" variant="ghost" :label="t('crm.segments.removeRule', { rule: fieldLabel })" @click="editor.remove(rule.id)" />
    </div>
    <div v-if="open" class="space-y-2 border-t border-line-soft p-3">
      <UiSelect v-model="field" :label="t('crm.segments.about')" :options="fields" :disabled="editor.readonly" />
      <UiSelect v-model="op" :label="t('crm.segments.operator')" :options="ops" :disabled="editor.readonly" />
      <SegmentValue :rule="rule" :attributes="editor.attributes" :disabled="editor.readonly" @change="editor.change(rule.id, $event)" />
      <p v-if="problem" class="text-caption text-danger">{{ t(`crm.segments.problem.${problem}`) }}</p>
    </div>
  </div>
</template>
