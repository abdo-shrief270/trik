<script setup lang="ts">
import { LIMITS, issueFor, joinWait, parseCount, splitWait, type Definition, type FieldIssue, type WaitUnit } from '../utils/automations'

/**
 * The automation's own settings: its name and note, where it stands among rules that answer the same message
 * (`priority`), and its limits (once per customer, a pause between runs, which consent free texts need, ending
 * when the customer orders).
 */
export interface AutomationMeta { name: string; description: string; priority: number }
const props = withDefaults(defineProps<{ meta: AutomationMeta; definition: Definition; issues?: FieldIssue[]; disabled?: boolean }>(), { issues: () => [], disabled: false })
const emit = defineEmits<{ 'update:meta': [meta: AutomationMeta]; 'update:settings': [settings: NonNullable<Definition['settings']>]; 'update:exit': [exit: NonNullable<Definition['exit']>] }>()
const { t } = useI18n()
const err = (field: string) => {
  const issue = issueFor(props.issues, 'settings', field)
  return issue ? t(`automations.issue.${issue.key}`) : undefined
}
const name = computed({ get: () => props.meta.name, set: (v: string) => emit('update:meta', { ...props.meta, name: v }) })
const description = computed({ get: () => props.meta.description, set: (v: string) => emit('update:meta', { ...props.meta, description: v }) })
const priority = computed({ get: () => String(props.meta.priority), set: (v: string) => { const n = parseCount(v, 0, LIMITS.priorityMax); if (n !== null) emit('update:meta', { ...props.meta, priority: n }) } })

const settings = computed(() => props.definition.settings ?? {})
const setting = (patch: NonNullable<Definition['settings']>) => emit('update:settings', { ...settings.value, ...patch })
const once = computed({ get: () => !!settings.value.once_per_contact, set: (v: boolean) => setting({ once_per_contact: v }) })
const purpose = computed({ get: () => settings.value.purpose ?? 'utility', set: (v: string) => setting({ purpose: v === 'marketing' ? 'marketing' : 'utility' }) })
const cooldown = computed(() => splitWait(settings.value.cooldown_minutes ?? 0))
const unit = ref<WaitUnit>(cooldown.value.unit)
const amount = computed({
  get: () => String(cooldown.value.unit === unit.value ? cooldown.value.amount : Math.round((settings.value.cooldown_minutes ?? 0) / (unit.value === 'days' ? 1440 : unit.value === 'hours' ? 60 : 1))),
  set: (v: string) => { if (/^\d{1,6}$/.test(v.trim())) setting({ cooldown_minutes: joinWait(Number(v.trim()), unit.value, 0, LIMITS.cooldownMax) }) },
})
const unitModel = computed({ get: () => unit.value as string, set: (u: string) => { const n = Number(amount.value) || 0; unit.value = u as WaitUnit; setting({ cooldown_minutes: joinWait(n, unit.value, 0, LIMITS.cooldownMax) }) } })
const unitOptions = computed(() => (['minutes', 'hours', 'days'] as const).map((u) => ({ value: u as string, label: t(`automations.units.${u}.label`) })))
const onOrder = computed({ get: () => !!props.definition.exit?.on_order, set: (v: boolean) => emit('update:exit', { on_order: v }) })
</script>

<template>
  <div class="flex flex-col gap-3.5" data-settings-panel>
    <UiInput v-model="name" :label="t('automations.field.name')" :error="err('name') ?? (name.trim() ? undefined : t('forms.required'))" dir="auto" required :disabled="disabled" />
    <UiTextarea v-model="description" :label="t('automations.field.description')" :hint="t('automations.field.descriptionHint')" :rows="2" :maxlength="LIMITS.description" dir="auto" :error="err('description')" :disabled="disabled" />
    <UiInput v-model="priority" :label="t('automations.field.priority')" :hint="t('automations.field.priorityHint')" inputmode="numeric" dir="ltr" :error="err('priority')" :disabled="disabled" />

    <section class="flex flex-col gap-3.5 border-t border-line pt-3.5" :aria-label="t('automations.limits.title')">
      <h3 class="text-body font-semibold">{{ t('automations.limits.title') }}</h3>
      <UiSwitch v-model="once" :label="t('automations.limits.once')" :description="t('automations.limits.onceHint')" :disabled="disabled" />
      <div class="grid grid-cols-2 gap-2.5">
        <UiInput v-model="amount" :label="t('automations.limits.cooldown')" inputmode="numeric" dir="ltr" :error="err('cooldown_minutes')" :disabled="disabled" />
        <UiSelect v-model="unitModel" :label="t('automations.field.unit')" :options="unitOptions" :disabled="disabled" />
      </div>
      <p class="-mt-2 text-caption text-muted">{{ t('automations.limits.cooldownHint') }}</p>
      <UiSwitch v-model="onOrder" :label="t('automations.limits.exitOnOrder')" :description="t('automations.limits.exitOnOrderHint')" :disabled="disabled" />
      <UiSegmented v-model="purpose" :label="t('automations.limits.purpose')" block :options="[{ value: 'utility', label: t('automations.limits.utility'), disabled }, { value: 'marketing', label: t('automations.limits.marketing'), disabled }]" />
      <p class="-mt-2 text-caption text-muted">{{ t(`automations.limits.${purpose}Hint`) }}</p>
      <p class="text-caption text-muted">{{ t('automations.limits.daily') }}</p>
    </section>
  </div>
</template>
