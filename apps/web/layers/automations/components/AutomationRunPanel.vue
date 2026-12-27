<script setup lang="ts">
import type { operations } from '~/types/api'
import { formatUsd } from '../../analytics/utils/reports'
import type { TimelineItem } from '../../ui/components/UiTimeline.vue'
import { codeKey, exitKey, runTone, STEP_LOOK, type AutomationRun } from '../utils/automations'
import { findStep, type Flow, type StepType } from '../utils/flow'

/** One customer's run in the end panel (W42): each step it took, what was skipped and why, and what it cost. */
type Detail = operations['getAutomationRun']['responses'][200]['content']['application/json']['data']
const props = defineProps<{ run: AutomationRun; flow: Flow | null; version: number | null }>()
const emit = defineEmits<{ close: [] }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const { enabled } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const { stepTitle, triggerTitle } = useAutomationText()
const detail = ref<Detail | null>(null)
const error = ref(false)
async function load() {
  const { id, automation_id } = props.run
  error.value = false
  try {
    const data = (await call(useApi().GET('/automations/{automation}/runs/{run}', { params: { ...inWorkspace(), path: { automation: automation_id, run: id } } }))).data
    if (id === props.run.id) detail.value = data
  } catch {
    if (id === props.run.id && !detail.value) error.value = true
  }
}
watch(() => props.run.id, () => { detail.value = null; void load() }, { immediate: true })
useLive('automations', load, { gap: 3_000 })
const when = useWhen()
const at = (iso?: string | null) => when(iso, true)
const text = (id: unknown) => (typeof id === 'string' && id ? id : null)
const order = computed(() => text(props.run.context.order_id))
const chat = computed(() => text(props.run.context.conversation_id))
const name = computed(() => props.run.contact?.name || shownPhone(props.run.contact?.phone, formatPhone))

const items = computed<TimelineItem[]>(() => {
  const d = detail.value
  if (!d) return []
  const steps = d.steps.map((s, i): TimelineItem => {
    const own = findStep(props.flow ?? { steps: [] }, s.step_id)
    const type = s.type as StepType
    const because = s.code ? t(codeKey(s.code)) : s.status === 'waiting' ? t('automations.run.waiting') : s.type === 'branch' && s.outcome && typeof s.outcome.result === 'boolean' ? t(s.outcome.result ? 'automations.yes' : 'automations.no') : ''
    return {
      id: `${s.step_id}:${i}`, title: own ? stepTitle(own) : t(`automations.steps.${type}.title`), meta: formatTime(s.at, locale.value, timeZone.value), icon: STEP_LOOK[type]?.icon,
      body: [s.status === 'skipped' ? t('automations.run.skipped') : '', because, s.cost_micros ? formatUsd(s.cost_micros, locale.value) : ''].filter(Boolean).join(' · ') || undefined,
      tone: s.status === 'failed' ? 'danger' : s.status === 'skipped' ? 'warning' : s.status === 'done' ? 'success' : 'info',
    }
  })
  return [{ id: 'start', title: triggerTitle({ type: d.trigger as never }), meta: formatTime(d.started_at, locale.value, timeZone.value), icon: 'bolt', tone: 'success' }, ...steps]
})
const sent = computed(() => detail.value?.steps.filter((s) => s.message_id).length ?? 0)
</script>

<template>
  <UiEndPanel :title="name" :subtitle="`${at(run.started_at)}${version ? ` · v${version}` : ''}`" @close="emit('close')">
    <template #avatar><UiAvatar :id="run.contact?.id" :name="run.contact?.name || '?'" size="sm" /></template>
    <p class="flex flex-wrap items-center gap-2">
      <UiChip :tone="runTone(run.status)">{{ t(`automations.runStatus.${run.status}`) }}</UiChip>
      <span class="text-caption text-muted">{{ run.status === 'waiting' && run.next_at ? t('automations.run.until', { at: at(run.next_at) }) : run.status === 'exited' ? t(exitKey(run.exit_reason)) : run.error ? t(codeKey(run.error.code)) : '' }}</span>
    </p>
    <UiErrorState v-if="error" compact :message="t('automations.run.failed')" @retry="load" />
    <UiSkeletonRows v-else-if="!detail" shape="list" :rows="4" />
    <template v-else>
      <section class="rounded-card border border-line bg-surface p-3.5"><UiTimeline :label="t('automations.run.steps')" :items="items" /></section>
      <section class="rounded-card border border-line bg-surface px-3.5 py-2">
        <CampaignFacts
:rows="[
          { key: 'steps', label: t('automations.run.taken'), value: formatNumber(detail.steps_taken, locale) },
          { key: 'sent', label: t('automations.run.sent'), value: formatNumber(sent, locale) },
          { key: 'cost', label: t('automations.run.cost'), value: formatUsd(detail.cost_micros, locale) },
        ]" />
      </section>
      <div class="flex flex-wrap gap-2 [&>*]:flex-1">
        <UiButton v-if="chat && can('inbox.conversations.view') && enabled('inbox')" variant="secondary" :to="{ path: '/inbox', query: { c: chat } }"><UiIcon name="chat" :size="16" />{{ t('customers.openChat') }}</UiButton>
        <UiButton v-if="order && can('orders.orders.view') && enabled('orders')" variant="secondary" :to="`/orders/${order}`">{{ t('automations.run.openOrder') }}</UiButton>
      </div>
    </template>
  </UiEndPanel>
</template>
