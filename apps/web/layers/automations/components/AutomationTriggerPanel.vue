<script setup lang="ts">
import { blankCondition, conditionOk, joinWait, parseKeywords, splitWait, TRIGGER_GROUPS } from '../utils/automations'
import { MAX_CONDITIONS, type Condition, type Trigger, type TriggerType } from '../utils/flow'

/** What starts the automation and for whom: the trigger with its settings, the conditions to enter, and the limits per customer. */
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const ed = useAutomationEditorContext()
const { flow, editable, checked } = ed
const { tags } = useAutomationText()
const trigger = computed(() => flow.value.trigger)
const set = (p: Partial<Trigger>) => trigger.value && ed.setFlow({ trigger: { ...trigger.value, ...p } }, `trigger:${Object.keys(p).join()}`)
const codes = computed(() => ed.issuesOf('trigger').map((i) => i.code).filter((c) => checked.value || c.startsWith('refused') || c.endsWith('-range')))
const err = (c: string) => (codes.value.includes(c) ? t(`automations.issues.${c}`) : undefined)
const type = computed({ get: () => trigger.value?.type ?? '', set: (v) => { if (v) ed.setTrigger(v as TriggerType) } })
const options = computed(() => TRIGGER_GROUPS.flatMap((g) => g.types.map((v) => ({ value: v, label: t(`automations.triggers.${v}.title`) }))))

// typed as people write a list; the API gets words. The text is kept as typed while it says the same words.
const words = ref('')
watch(() => trigger.value?.keywords, (k) => { if (k && parseKeywords(words.value).join() !== k.join()) words.value = k.join(t('automations.listJoin')) }, { immediate: true })
const int = (v: string) => { const n = Number.parseInt(toWesternDigits(v), 10); return Number.isFinite(n) ? n : 0 }
const cart = computed(() => splitWait(trigger.value?.after_minutes ?? 60))
const cool = computed(() => splitWait(flow.value.settings.cooldown_minutes))

const setCondition = (i: number, c: Condition) => ed.setFlow({ conditions: flow.value.conditions.map((x, n) => (n === i ? c : x)) }, `condition:${i}`)
const settings = (p: Partial<typeof flow.value.settings>) => ed.setFlow({ settings: { ...flow.value.settings, ...p } }, `settings:${Object.keys(p).join()}`)
</script>

<template>
  <UiEndPanel :title="t('automations.trigger.title')" @close="emit('close')">
    <UiSelect v-model="type" :label="t('automations.trigger.when')" :options="options" :placeholder="t('automations.trigger.pick')" :disabled="!editable" :error="err('trigger-missing')" />
    <template v-if="trigger">
      <template v-if="trigger.type === 'keyword'">
        <UiTextarea v-model="words" :label="t('automations.trigger.keywords')" :hint="t('automations.trigger.keywordsHint')" :rows="3" dir="auto" :disabled="!editable" :error="err('keywords-missing')" @update:model-value="set({ keywords: parseKeywords($event) })" />
        <UiSelect :model-value="trigger.match ?? 'word'" :label="t('automations.trigger.match')" :disabled="!editable" :options="(['word', 'exact', 'contains'] as const).map((m) => ({ value: m, label: t(`automations.trigger.matches.${m}`) }))" @update:model-value="set({ match: $event as 'word' })" />
      </template>
      <UiCheckbox v-else-if="trigger.type === 'message_received'" :model-value="!!trigger.new_conversation_only" :label="t('automations.triggers.message_received.newOnly')" :disabled="!editable" @update:model-value="set({ new_conversation_only: $event })" />
      <div v-else-if="trigger.type === 'cart_abandoned'" class="grid grid-cols-2 gap-2">
        <UiInput :model-value="String(cart.n)" :label="t('automations.trigger.cartAfter')" inputmode="numeric" dir="ltr" :disabled="!editable" :error="err('cart-range')" @update:model-value="set({ after_minutes: joinWait(int($event), cart.unit) })" />
        <UiSelect :model-value="cart.unit" :label="t('automations.panel.unit')" :disabled="!editable" :options="(['minutes', 'hours', 'days'] as const).map((u) => ({ value: u, label: t(`automations.panel.units.${u}`) }))" @update:model-value="set({ after_minutes: joinWait(cart.n, $event as 'hours') })" />
      </div>
      <UiInput v-else-if="trigger.type === 'customer_inactive'" :model-value="trigger.days ? String(trigger.days) : ''" :label="t('automations.trigger.days')" :hint="t('automations.issues.days-range')" inputmode="numeric" dir="ltr" :disabled="!editable" :error="err('days-range')" @update:model-value="set({ days: int($event) })" />
      <UiInput v-else-if="trigger.type === 'campaign_reply'" :model-value="String(trigger.within_hours ?? 72)" :label="t('automations.trigger.within')" :hint="t('automations.issues.reply-range')" inputmode="numeric" dir="ltr" :disabled="!editable" :error="err('reply-range')" @update:model-value="set({ within_hours: int($event) })" />
      <UiSelect v-else-if="trigger.type === 'contact_tagged'" :model-value="trigger.tag_id ?? ''" :label="t('automations.panel.tag.which')" :options="tags.map((x) => ({ value: x.id, label: x.name }))" :placeholder="t('automations.conditions.pick')" :disabled="!editable" :error="err('tag-missing')" @update:model-value="set({ tag_id: $event })" />
      <UiInput v-else-if="trigger.type === 'button_reply'" :model-value="(trigger.reply_ids ?? []).join(', ')" :label="t('automations.trigger.replies')" :hint="t('automations.trigger.repliesHint')" dir="ltr" :disabled="!editable" @change="set({ reply_ids: parseKeywords(($event.target as HTMLInputElement).value) })" />
    </template>
    <UiAlert v-for="c in codes.filter((x) => x.startsWith('refused'))" :key="c" tone="danger">{{ t(`automations.issues.${c}`) }}</UiAlert>

    <UiEndPanelSection :title="t('automations.conditions.title')">
      <p class="text-caption text-muted">{{ t('automations.conditions.sub') }}</p>
      <ul class="mt-2 flex flex-col gap-3">
        <li v-for="(c, i) in flow.conditions" :key="i" class="border-b border-line-soft pb-3 last:border-b-0" :aria-label="t('automations.conditions.nth', { n: i + 1 })">
          <ConditionEditor :model-value="c" :trigger="trigger?.type" :disabled="!editable" @update:model-value="setCondition(i, $event)" />
          <p v-if="checked && !conditionOk(c)" class="mt-1 text-caption text-danger">{{ t('automations.issues.condition') }}</p>
          <button v-if="editable" type="button" class="relative mt-1.5 text-caption text-danger hit-44 hover:underline" @click="ed.setFlow({ conditions: flow.conditions.filter((_, n) => n !== i) })">{{ t('automations.conditions.remove') }}</button>
        </li>
      </ul>
      <UiButton v-if="editable && flow.conditions.length < MAX_CONDITIONS" class="mt-1" variant="secondary" size="sm" @click="ed.setFlow({ conditions: [...flow.conditions, blankCondition('contact.orders')] })"><UiIcon name="plus" :size="14" />{{ t('automations.conditions.add') }}</UiButton>
    </UiEndPanelSection>

    <UiEndPanelSection :title="t('automations.limits.title')">
      <div class="flex flex-col gap-3">
        <UiSwitch :model-value="flow.settings.once_per_contact" :label="t('automations.limits.once')" :disabled="!editable" @update:model-value="settings({ once_per_contact: $event })" />
        <UiSwitch :model-value="flow.onOrder" :label="t('automations.limits.onOrder')" :disabled="!editable" @update:model-value="ed.setFlow({ onOrder: $event })" />
        <div v-if="!flow.settings.once_per_contact" class="grid grid-cols-2 gap-2">
          <UiInput :model-value="String(cool.n)" :label="t('automations.limits.cooldown')" inputmode="numeric" dir="ltr" :disabled="!editable" @update:model-value="settings({ cooldown_minutes: Math.min(43200, joinWait(int($event), cool.unit)) })" />
          <UiSelect :model-value="cool.unit" :label="t('automations.panel.unit')" :disabled="!editable" :options="(['minutes', 'hours', 'days'] as const).map((u) => ({ value: u, label: t(`automations.panel.units.${u}`) }))" @update:model-value="settings({ cooldown_minutes: Math.min(43200, joinWait(cool.n, $event as 'hours')) })" />
        </div>
        <UiSelect :model-value="flow.settings.purpose" :label="t('automations.limits.purpose')" :hint="t(`automations.limits.purposeHint.${flow.settings.purpose}`)" :disabled="!editable" :options="(['utility', 'marketing'] as const).map((p) => ({ value: p, label: t(`campaigns.category.${p}`) }))" @update:model-value="settings({ purpose: $event as 'utility' })" />
      </div>
    </UiEndPanelSection>
  </UiEndPanel>
</template>
