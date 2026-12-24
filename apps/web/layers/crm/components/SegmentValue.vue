<script setup lang="ts">
import { attributeOf, kindOf, needsValue, type DraftRule } from '../utils/segments'
import type { AttributeDefinition } from '../../contacts/utils/customers'

/** The value of one segment rule: the control that fits its field. Nothing for an operator that takes no value. */
const props = defineProps<{ rule: DraftRule; attributes: readonly AttributeDefinition[]; disabled?: boolean; invalid?: boolean }>()
const emit = defineEmits<{ change: [Partial<DraftRule>] }>()
const { t } = useI18n()
const { currency } = useWorkspaceSettings()
const { tags } = useInboxTags()
const governorates = useGovernorates()

const kind = computed(() => kindOf(props.rule.field))
const attribute = computed(() => attributeOf(props.rule.field, props.attributes))
const text = computed({ get: () => props.rule.value, set: (value: string) => emit('change', { value }) })
const list = computed({ get: () => props.rule.list, set: (v: string[]) => emit('change', { list: v }) })
const label = computed(() => t('crm.segments.value'))
const opt = (path: string, ids: readonly string[]) => ids.map((value) => ({ value, label: t(`${path}.${value}`) }))
const choices = computed(() => {
  switch (kind.value) {
    case 'bool': return [{ value: 'true', label: t('crm.segments.yes') }, { value: 'false', label: t('crm.segments.no') }]
    case 'language': return opt('customers.profile.languages', ['ar', 'en'])
    case 'consent': return opt('consent.status', ['granted', 'revoked', 'none'])
    case 'flag': return opt('customers.filter.flagIs', ['refusals', 'high_risk_order', 'manual', 'any'])
    case 'tag': {
      const known = tags.value.map((x) => ({ value: x.id, label: x.name }))
      // a tag that was deleted since: the rule still says so instead of looking empty
      return props.rule.value && !known.some((x) => x.value === props.rule.value) ? [...known, { value: props.rule.value, label: t('crm.segments.tagGone') }] : known
    }
    case 'attribute': {
      const options = attribute.value?.type === 'select' ? attribute.value.options.map((o) => ({ value: o, label: o })) : null
      return options && props.rule.value && !options.some((o) => o.value === props.rule.value) ? [...options, { value: props.rule.value, label: props.rule.value }] : options
    }
    default: return null
  }
})
const many = computed(() => (kind.value === 'tiers' ? opt('customers.tier', ['vip', 'regular', 'new']) : kind.value === 'governorates' ? governorates.options.value : null))
</script>

<template>
  <template v-if="needsValue(rule.op)">
    <ManyPick v-if="many" v-model="list" :label="label" :options="many" :disabled="disabled" />
    <UiSelect v-else-if="choices" v-model="text" :label="label" hide-label :options="choices" :placeholder="t('crm.segments.choose')" :disabled="disabled" />
    <UiDateField v-else-if="attribute?.type === 'date'" v-model="text" :label="label" hide-label :disabled="disabled" />
    <UiInput v-else-if="kind === 'days'" v-model="text" inputmode="numeric" :label="label" hide-label :suffix="t('crm.segments.days')" :disabled="disabled" maxlength="4" autocomplete="off" />
    <UiInput v-else-if="kind === 'money'" v-model="text" inputmode="decimal" :label="label" hide-label :suffix="currency" :disabled="disabled" dir="ltr" maxlength="14" autocomplete="off" />
    <UiInput v-else-if="kind === 'count' || attribute?.type === 'number'" v-model="text" inputmode="decimal" :label="label" hide-label :disabled="disabled" dir="ltr" maxlength="20" autocomplete="off" />
    <UiInput v-else v-model="text" :label="label" hide-label :placeholder="kind === 'product' ? t('crm.segments.productHint') : undefined" :disabled="disabled" dir="auto" :maxlength="kind === 'product' ? 255 : 200" autocomplete="off" />
  </template>
</template>
