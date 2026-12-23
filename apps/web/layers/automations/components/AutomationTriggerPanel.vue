<script setup lang="ts">
import { LIMITS, TRIGGER_GROUPS, blankCondition, blankTrigger, isTriggerType, issueFor, parseCount, type Condition, type Definition, type FieldIssue, type Trigger, type TriggerType } from '../utils/automations'

/**
 * What starts the automation, and who may enter: the trigger with the fields of its type, then the entry
 * conditions (all must hold, up to 10).
 */
const props = withDefaults(defineProps<{ definition: Definition; issues?: FieldIssue[]; disabled?: boolean }>(), { issues: () => [], disabled: false })
const emit = defineEmits<{ 'update:trigger': [trigger: Trigger]; 'update:conditions': [conditions: Condition[]] }>()
const { t, locale } = useI18n()
const refs = useAutomationRefs()

const trigger = computed(() => props.definition.trigger)
const set = (patch: Partial<Trigger>) => { if (trigger.value) emit('update:trigger', { ...trigger.value, ...patch }) }
const err = (field: string) => {
  const issue = issueFor(props.issues, 'trigger', field)
  return issue ? t(`automations.issue.${issue.key}`) : undefined
}
const type = computed({ get: () => trigger.value?.type ?? '', set: (v: string) => { if (isTriggerType(v)) emit('update:trigger', blankTrigger(v)) } })
const typeOptions = computed(() => TRIGGER_GROUPS.flatMap((g) => g.types.map((x: TriggerType) => ({ value: x as string, label: `${t(`automations.triggerGroup.${g.group}`)}: ${t(`automations.trigger.${x}.name`)}` }))))

// keywords and reply ids: one field, added with Enter or a comma
const word = ref('')
const listKey = computed(() => (trigger.value?.type === 'button_reply' ? 'reply_ids' : 'keywords'))
const words = computed(() => trigger.value?.[listKey.value] ?? [])
function addWords() {
  const fresh = word.value.split(/[,،\n]/).map((w) => w.trim()).filter((w) => w && [...w].length <= (listKey.value === 'keywords' ? LIMITS.keyword : 256))
  if (fresh.length) set({ [listKey.value]: [...new Set([...words.value, ...fresh])].slice(0, LIMITS.keywords) })
  word.value = ''
}
const removeWord = (w: string) => set({ [listKey.value]: words.value.filter((x) => x !== w) })
const match = computed({ get: () => trigger.value?.match ?? 'word', set: (v: string) => set({ match: v === 'exact' || v === 'contains' ? v : 'word' }) })
const matchOptions = computed(() => (['word', 'exact', 'contains'] as const).map((m) => ({ value: m as string, label: t(`automations.match.${m}.label`) })))

const number = (key: 'within_hours' | 'after_minutes' | 'days', min: number, max: number) => computed({
  get: () => (trigger.value?.[key] === undefined ? '' : String(trigger.value[key])),
  set: (v: string) => { const n = parseCount(v, min, max); if (n !== null) set({ [key]: n }) },
})
const withinHours = number('within_hours', 1, 168)
const afterMinutes = number('after_minutes', 15, 10_080)
const days = number('days', 7, 365)
const newOnly = computed({ get: () => !!trigger.value?.new_conversation_only, set: (v: boolean) => set({ new_conversation_only: v }) })
const tagId = computed({ get: () => trigger.value?.tag_id ?? '', set: (v: string) => set({ tag_id: v }) })
const tagOptions = computed(() => {
  const known = refs.tags.value.map((x) => ({ value: x.id, label: x.name }))
  return tagId.value && !known.some((k) => k.value === tagId.value) ? [...known, { value: tagId.value, label: t('automations.unknown.tag') }] : known
})

const conditions = computed(() => props.definition.conditions ?? [])
const setCondition = (i: number, c: Condition) => emit('update:conditions', conditions.value.map((x, n) => (n === i ? c : x)))
const conditionError = (i: number) => (issueFor(props.issues, 'conditions', String(i)) ? t('automations.issue.condition') : undefined)
</script>

<template>
  <div class="flex flex-col gap-3.5" data-trigger-panel>
    <UiSelect v-model="type" :label="t('automations.field.trigger')" :options="typeOptions" :placeholder="t('automations.choose')" :error="err('type') ?? (trigger ? undefined : err(''))" :disabled="disabled" />
    <p v-if="trigger" class="text-caption text-muted">{{ t(`automations.trigger.${trigger.type}.hint`) }}</p>

    <template v-if="trigger?.type === 'keyword' || trigger?.type === 'button_reply'">
      <form class="flex items-end gap-1.5" @submit.prevent="addWords">
        <UiInput v-model="word" class="min-w-0 flex-1" :label="t(trigger.type === 'keyword' ? 'automations.field.keyword' : 'automations.field.replyId')" :hint="t(trigger.type === 'keyword' ? 'automations.field.keywordHint' : 'automations.field.replyIdHint')" dir="auto" :error="err(listKey)" :disabled="disabled || words.length >= LIMITS.keywords" />
        <UiButton type="submit" variant="secondary" :disabled="disabled || !word.trim()" class="mb-[1.375rem]">{{ t('automations.add') }}</UiButton>
      </form>
      <ul v-if="words.length" class="flex flex-wrap gap-1.5" :aria-label="t(trigger.type === 'keyword' ? 'automations.field.keywords' : 'automations.field.replyIds')">
        <li v-for="w in words" :key="w" class="inline-flex max-w-full items-center gap-1 rounded-chip bg-surface-sunken py-0.5 ps-2 pe-1 text-caption">
          <bdi class="truncate">{{ w }}</bdi>
          <button v-if="!disabled" type="button" class="relative grid size-4 shrink-0 place-items-center rounded-chip text-muted hit-44 hover:text-ink" :aria-label="t('automations.removeNamed', { name: w })" @click="removeWord(w)"><UiIcon name="x" :size="12" /></button>
        </li>
      </ul>
      <p v-if="words.length" class="text-caption text-muted">{{ t('automations.field.count', { n: formatNumber(words.length, locale), max: formatNumber(LIMITS.keywords, locale) }) }}</p>
      <UiSelect v-if="trigger.type === 'keyword'" v-model="match" :label="t('automations.field.match')" :options="matchOptions" :hint="t(`automations.match.${match}.hint`)" :error="err('match')" :disabled="disabled" />
    </template>
    <UiSwitch v-else-if="trigger?.type === 'message_received'" v-model="newOnly" :label="t('automations.field.newOnly')" :description="t('automations.field.newOnlyHint')" :disabled="disabled" />
    <UiInput v-else-if="trigger?.type === 'campaign_reply'" v-model="withinHours" :label="t('automations.field.withinHours')" :hint="t('automations.field.withinHoursHint')" inputmode="numeric" dir="ltr" :error="err('within_hours')" :disabled="disabled" />
    <UiInput v-else-if="trigger?.type === 'cart_abandoned'" v-model="afterMinutes" :label="t('automations.field.afterMinutes')" :hint="t('automations.field.afterMinutesHint')" inputmode="numeric" dir="ltr" :error="err('after_minutes')" :disabled="disabled" />
    <UiSelect v-else-if="trigger?.type === 'contact_tagged'" v-model="tagId" :label="t('automations.field.tag')" :options="tagOptions" :placeholder="t('automations.choose')" :error="err('tag_id')" :hint="refs.tags.value.length ? undefined : t('automations.field.tagsHidden')" :disabled="disabled" />
    <UiInput v-else-if="trigger?.type === 'customer_inactive'" v-model="days" :label="t('automations.field.days')" :hint="t('automations.field.daysHint')" inputmode="numeric" dir="ltr" :error="err('days')" :disabled="disabled" />

    <section class="mt-1 border-t border-line pt-3.5" :aria-label="t('automations.conditions.title')">
      <h3 class="text-body font-semibold">{{ t('automations.conditions.title') }}</h3>
      <p class="mt-0.5 text-caption text-muted">{{ t(conditions.length ? 'automations.conditions.all' : 'automations.conditions.none') }}</p>
      <ol class="mt-2.5 flex flex-col gap-2.5">
        <li v-for="(c, i) in conditions" :key="i" class="rounded-card border border-line bg-surface p-3">
          <div class="mb-2 flex items-center justify-between gap-2">
            <span class="text-caption font-medium text-muted">{{ t('automations.conditions.n', { n: formatNumber(i + 1, locale) }) }}</span>
            <UiButton v-if="!disabled" icon="trash" variant="ghost" size="sm" :label="t('automations.conditions.remove', { n: formatNumber(i + 1, locale) })" @click="emit('update:conditions', conditions.filter((_, n) => n !== i))" />
          </div>
          <AutomationConditionEditor :model-value="c" :legend="t('automations.conditions.n', { n: formatNumber(i + 1, locale) })" :disabled="disabled" :error="conditionError(i)" @update:model-value="setCondition(i, $event)" />
        </li>
      </ol>
      <UiButton v-if="!disabled && conditions.length < LIMITS.conditions" class="mt-2.5" size="sm" variant="secondary" @click="emit('update:conditions', [...conditions, blankCondition()])"><UiIcon name="plus" :size="14" />{{ t('automations.conditions.add') }}</UiButton>
    </section>
  </div>
</template>
