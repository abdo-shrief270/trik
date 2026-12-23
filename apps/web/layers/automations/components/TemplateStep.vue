<script setup lang="ts">
import type { components } from '~/types/api'
import { campaignTemplates } from '../../campaigns/utils/campaigns'
import { fillBody } from '../../inbox/utils/templates'
import type { Step } from '../utils/flow'

/** The template a step sends: approved marketing or utility ones of the number, its values, and how it will read. */
type Template = components['schemas']['Template']
const props = defineProps<{ step: Step; variables: string[]; disabled: boolean; issues: string[] }>()
const emit = defineEmits<{ patch: [p: Partial<Step>] }>()
const { t } = useI18n()
const { can } = usePermissions()
const { active, byId, loaded } = useWhatsAppNumbers()
const templates = shallowRef<Template[]>([])
const state = ref<'loading' | 'ready' | 'error' | 'none'>('loading')
const number = computed(() => props.step.number_id ?? active.value[0]?.id ?? null)
async function load() {
  const n = number.value
  if (!loaded.value) return
  if (!n || !can('whatsapp.templates.view')) return void (state.value = 'none')
  state.value = 'loading'
  try {
    const data = (await withRetry(() => call(useApi().GET('/whatsapp/numbers/{number}/templates', { params: { ...inWorkspace(), path: { number: n } } })))).data ?? []
    if (n !== number.value) return
    templates.value = data
    state.value = 'ready'
  } catch {
    if (n === number.value) state.value = 'error'
  }
}
watch([number, loaded], load, { immediate: true })

const choices = computed(() => campaignTemplates(templates.value))
const id = (x: { name?: string; language?: string } | null | undefined) => (x?.name ? `${x.name}:${x.language}` : '')
const chosen = computed(() => choices.value.find((c) => id(c.template) === id(props.step.template)) ?? null)
const support = computed(() => (chosen.value?.support.ok ? chosen.value.support : null))
const options = computed(() => [
  // the recipe's (or a removed) template stays named, and says it isn't approved
  ...(id(props.step.template) && !chosen.value ? [{ value: id(props.step.template), label: state.value === 'ready' ? t('automations.template.notApproved', { name: props.step.template!.name ?? '' }) : props.step.template!.name ?? '' }] : []),
  ...choices.value.map((c) => ({ value: id(c.template), label: `${c.template.name} · ${(c.template.language ?? '').replace('_', '-')}`, disabled: !c.support.ok })),
])
const pick = computed({
  get: () => id(props.step.template),
  set: (v) => {
    const c = choices.value.find((x) => id(x.template) === v)
    if (!c?.support.ok) return
    const old = props.step.template?.params ?? []
    // the first value is almost always the customer's name
    emit('patch', { template: { name: c.template.name ?? '', language: c.template.language ?? '', params: Array.from({ length: c.support.count }, (_, i) => old[i] ?? (i === 0 ? '{{contact.first_name}}' : '')) } })
  },
})
const params = computed(() => props.step.template?.params ?? [])
const count = computed(() => support.value?.count ?? params.value.length)
const setParam = (i: number, v: string) => emit('patch', { template: { ...props.step.template, params: Array.from({ length: count.value }, (_, n) => (n === i ? v : params.value[n] ?? '')) } })
const numbers = computed(() => [{ value: '', label: t('automations.template.anyNumber') }, ...active.value.map((n) => ({ value: n.id ?? '', label: n.label || n.verified_name || formatPhone(n.display_phone_number ?? '') }))])
const from = computed({ get: () => props.step.number_id ?? '', set: (v) => emit('patch', { number_id: v || undefined }) })
</script>

<template>
  <div class="flex flex-col gap-3">
    <UiErrorState v-if="state === 'error'" compact :message="t('automations.template.failed')" @retry="load" />
    <UiSelect
      v-model="pick" :label="t('campaigns.col.template')" :options="options" :placeholder="t(state === 'loading' ? 'ui.loading' : 'automations.template.pick')" :disabled="disabled || state === 'loading'"
      :hint="state === 'ready' && !choices.length ? t('campaigns.wizard.template.none') : t('automations.template.hint')" :error="issues.includes('template-missing') ? t('automations.issues.template-missing') : undefined"
    />
    <p v-if="state === 'ready' && step.template?.name && !chosen" class="text-caption text-warning">{{ t('automations.template.approveFirst') }} <NuxtLink to="/settings/whatsapp?tab=library" class="text-indigo hover:underline">{{ t('campaigns.side.templatesLibrary') }}</NuxtLink></p>
    <VariableText
      v-for="i in count" :key="i" single :model-value="params[i - 1] ?? ''" :label="t('inbox.templates.value', { v: `{{${i}}}` })" :variables="variables" :disabled="disabled" :maxlength="200"
      :error="issues.includes('params-empty') && !(params[i - 1] ?? '').trim() ? t('campaigns.wizard.problem.values') : undefined" @update:model-value="setParam(i - 1, $event)"
    />
    <CampaignMessagePreview v-if="support" :header="support.header" :body="fillBody(support.body, params)" :footer="support.footer" :buttons="support.buttons" />
    <UiSelect v-if="active.length > 1 || (step.number_id && !byId(step.number_id))" v-model="from" :label="t('campaigns.wizard.number')" :options="numbers" :disabled="disabled" />
  </div>
</template>
