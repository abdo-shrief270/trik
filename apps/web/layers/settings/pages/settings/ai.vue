<script setup lang="ts">
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { components } from '~/types/api'
import { AI_ACTIONS, AI_DEFAULT_BUDGET, AI_DIALECTS, AI_TONES, aiBody, aiForm, validateAi, withAction, type AiErrors } from '../../utils/ai'

/**
 * S20, the AI agent (#256 to #265): how it sounds, what it may do, when a person takes over, what it knows, its results
 * and its budget. The switch saves at once. Where only the reply assistant is on, the page is its usage and budget.
 */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()
useHead({ title: () => `${t('settingsNav.ai')} · ${t('brand.name')}` })
const agent = computed(() => enabled('ai_agent'))
const canManage = computed(() => can('ai.settings.manage'))
const off = computed(() => !canManage.value)

const { data, error, status, refresh } = useAsyncData(() => `ai-settings:${session.workspaceId}`, async () => (await call(useApi().GET('/ai/settings', { params: inWorkspace() }))).data, { watch: [() => session.workspaceId] })
const problem = computed(() => { const e: unknown = error.value?.cause ?? error.value; return e instanceof ApiError ? e : null })
const form = useSettingsDraft(() => (data.value ? aiForm(data.value) : null))
const f = form.draft
const errors = ref<AiErrors>({})
const { busy, run } = useSettingsAction()
async function save() {
  if (!f.value) return
  errors.value = validateAi(f.value)
  if (Object.keys(errors.value).length) return void nextTick(() => focusFirstInvalid(document))
  await run('save', async () => {
    data.value = (await call(useApi().PUT('/ai/settings', { params: inWorkspace(), body: aiBody(f.value!, form.changed.value) }))).data
    form.commit(aiForm(data.value))
    void usage.refresh()
  }, t('settingsUi.saved'))
}
const toggle = (on: boolean) => run('enabled', async () => {
  const res = (await call(useApi().PUT('/ai/settings', { params: inWorkspace(), body: { agent_enabled: on } }))).data
  data.value = { ...data.value, agent_enabled: res.agent_enabled }
}, t(on ? 'ai.onDone' : 'ai.offDone'))

const { data: teams } = useAsyncData(() => `ai-teams:${session.workspaceId}`, async () => { try { return (await call(useApi().GET('/team/teams', { params: inWorkspace() }))).data ?? [] } catch { return [] } }, { default: () => [], watch: [() => session.workspaceId] })
const teamOptions = computed(() => {
  const list = teams.value.map((x) => ({ value: x.id ?? '', label: x.name ?? '' }))
  const current = f.value?.handoff_team_id
  if (current && !list.some((o) => o.value === current)) list.push({ value: current, label: t('rulesPage.deletedTeam') })
  return [{ value: '', label: t('ai.handoff.anyone') }, ...list]
})

// ---- usage and budget
const usage = useAsyncData(() => `ai-usage:${session.workspaceId}`, async () => (await call(useApi().GET('/ai/usage', { params: inWorkspace() }))).data, { watch: [() => session.workspaceId] })
const usd = (micros: number | undefined) => formatMoney({ amount: Math.round((micros ?? 0) / 10_000), currency: 'USD' }, locale.value)
const used = computed(() => { const u = usage.data.value; return u?.budget_micros ? Math.min(1, (u.spent_micros ?? 0) / u.budget_micros) : 0 })
const usageColumns = computed<TableColumn[]>(() => [{ id: 'feature', label: t('ai.usage.for'), primary: true }, { id: 'calls', label: t('ai.usage.calls'), numeric: true }, { id: 'cost', label: t('ai.usage.cost'), numeric: true }])
const usageRows = computed(() => (usage.data.value?.by_feature ?? []).map((r) => ({ ...r, id: r.feature ?? '' })))

// ---- ask the knowledge what it finds
const question = ref('')
const pieces = ref<components['schemas']['AiKnowledgePiece'][] | null>(null)
const ask = async () => {
  if (question.value.trim()) await run('ask', async () => { pieces.value = (await call(useApi().POST('/ai/knowledge/search', { params: inWorkspace(), body: { query: question.value.trim() } }))).data })
}
const count = ref<number | null>(null)
const reviewing = ref(false)
const log = ref(false)
const knowledgeKey = ref(0)
const sections = computed(() => (agent.value
  ? [{ id: 'agent', label: t('ai.tabs.agent') }, { id: 'may', label: t('ai.may.title') }, { id: 'handoff', label: t('ai.handoff.title') }, { id: 'knowledge', label: t('ai.knowledge.title'), count: count.value }, { id: 'results', label: t('ai.results.title') }, { id: 'usage', label: t('ai.tabs.usage') }]
  : [{ id: 'usage', label: t('ai.tabs.usage') }]))
</script>

<template>
  <SettingsFrame :subtitle="t('ai.sub')" :feature="['ai_agent', 'ai_assist']" permission="ai.settings.view" :dirty="f && canManage ? form.changes.value : undefined" :saving="busy === 'save'" @save="save" @discard="form.reset(); errors = {}">
    <template v-if="agent && f" #tabs><SettingsJump :label="t('settingsNav.ai')" :sections="sections" /></template>
    <template v-if="error">
      <UiEmptyState v-if="problem?.status === 404" icon="bolt" :title="t('shipping.unavailable.title')" :body="t('ai.unavailable')" />
      <UiErrorState v-else :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" :request-id="problem?.problem.requestId" :retrying="status === 'pending'" @retry="refresh()" />
    </template>
    <template v-else-if="!f || !data"><UiSkeleton class="h-20" /><UiSkeleton class="h-96" /></template>
    <template v-else>
      <UiAlert v-if="off" tone="info">{{ t('settingsUi.readOnly') }}</UiAlert>
      <template v-if="agent">
        <SettingsCard id="agent">
          <SettingsRow :label="t('ai.enable')" :hint="t('ai.enableHint')" inline><span class="text-caption text-muted max-md:hidden">{{ t('settingsUi.savedAtOnce') }}</span><UiSwitch :model-value="!!data.agent_enabled" :label="t('ai.enable')" hide-label :disabled="off" :loading="busy === 'enabled'" @update:model-value="toggle" /></SettingsRow>
        </SettingsCard>
        <SettingsCard :title="t('ai.voice.title')">
          <SettingsRow :label="t('ai.voice.name')"><UiInput v-model="f.brand_name" class="w-full" :label="t('ai.voice.name')" hide-label maxlength="120" dir="auto" :placeholder="session.workspace?.name" :disabled="off" /></SettingsRow>
          <SettingsRow :label="t('ai.voice.tone')" auto><UiSegmented v-model="f.tone" :label="t('ai.voice.tone')" :options="AI_TONES.map((x) => ({ value: x, label: t(`ai.voice.tones.${x}`), disabled: off }))" /></SettingsRow>
          <SettingsRow :label="t('ai.voice.language')"><UiSelect v-model="f.reply_language" class="w-full" :label="t('ai.voice.language')" hide-label :options="(['match', 'ar', 'en'] as const).map((x) => ({ value: x, label: t(`ai.voice.languages.${x}`) }))" :disabled="off" /></SettingsRow>
          <SettingsRow v-if="f.reply_language !== 'en'" :label="t('ai.voice.dialect')"><UiSelect v-model="f.dialect" class="w-full" :label="t('ai.voice.dialect')" hide-label :options="AI_DIALECTS.map((x) => ({ value: x, label: t(`ai.voice.dialects.${x}`) }))" :disabled="off" /></SettingsRow>
          <SettingsRow :label="t('ai.voice.instructions')" :hint="t('ai.voice.instructionsHint')" stack><UiTextarea v-model="f.instructions" class="w-full" :label="t('ai.voice.instructions')" hide-label :rows="4" :maxlength="2000" dir="auto" :disabled="off" /></SettingsRow>
          <div class="grid gap-3 px-4 py-3 sm:grid-cols-2">
            <UiTextarea v-model="f.greeting_ar" :label="t('ai.voice.greetingAr')" :rows="2" :maxlength="1000" dir="rtl" :disabled="off" />
            <UiTextarea v-model="f.greeting_en" :label="t('ai.voice.greetingEn')" :rows="2" :maxlength="1000" dir="ltr" :disabled="off" />
          </div>
        </SettingsCard>

        <SettingsCard id="may" :title="t('ai.may.title')" :description="t('ai.may.sub')">
          <SettingsRow :label="t('ai.may.catalog')" :hint="t('ai.may.catalogHint')" inline><UiSwitch :model-value="f.use_catalog && f.allowed_actions.includes('products')" :label="t('ai.may.catalog')" hide-label :disabled="off" @update:model-value="f.use_catalog = $event; f.allowed_actions = withAction(f.allowed_actions, 'products', $event)" /></SettingsRow>
          <SettingsRow v-for="a in AI_ACTIONS" :key="a" :label="t(`ai.may.${a}`)" :hint="t(`ai.may.${a}_hint`)" inline><UiSwitch :model-value="f.allowed_actions.includes(a)" :label="t(`ai.may.${a}`)" hide-label :disabled="off" @update:model-value="f.allowed_actions = withAction(f.allowed_actions, a, $event)" /></SettingsRow>
        </SettingsCard>

        <SettingsCard id="handoff" :title="t('ai.handoff.title')" :description="t('ai.handoff.sub')">
          <SettingsRow :label="t('ai.handoff.topics')" :hint="t('ai.handoff.topicsHint')" stack><SettingsWords v-model="f.escalation_topics" class="w-full" :label="t('ai.handoff.addTopic')" :max="50" :max-length="80" :disabled="off" /></SettingsRow>
          <SettingsRow :label="t('ai.handoff.team')"><UiSelect v-model="f.handoff_team_id" class="w-full" :label="t('ai.handoff.team')" hide-label :options="teamOptions" :disabled="off" /></SettingsRow>
          <SettingsRow :label="t('ai.handoff.after')" :hint="t('ai.handoff.afterHint')" auto><UiInput v-model="f.max_turns" class="w-full md:w-32" type="number" inputmode="numeric" min="1" max="50" dir="ltr" :label="t('ai.handoff.after')" hide-label :suffix="t('ai.handoff.replies')" :error="errors.max_turns ? t('ai.errors.turns') : undefined" :disabled="off" /></SettingsRow>
          <div class="grid gap-3 px-4 py-3 sm:grid-cols-2">
            <UiTextarea v-model="f.handoff_ar" :label="t('ai.handoff.saysAr')" :rows="2" :maxlength="1000" dir="rtl" :disabled="off" />
            <UiTextarea v-model="f.handoff_en" :label="t('ai.handoff.saysEn')" :rows="2" :maxlength="1000" dir="ltr" :disabled="off" />
          </div>
        </SettingsCard>
        <AiKnowledge :key="knowledgeKey" :can-manage="canManage" @count="count = $event" />
        <AiResults @review="reviewing = true" @actions="log = true" />
      </template>

      <SettingsCard id="usage" :title="t('ai.usage.title')">
        <div v-if="usage.data.value" class="px-4 py-3.5">
          <p class="flex flex-wrap items-baseline gap-x-2"><bdi class="text-h1 font-bold tabular-nums">{{ usd(usage.data.value.spent_micros) }}</bdi><span class="text-muted">{{ t('ai.usage.of', { budget: usd(usage.data.value.budget_micros), percent: formatPercent(used, locale, 0) }) }}</span></p>
          <div class="mt-2 h-1.5 overflow-hidden rounded-pill bg-surface-sunken" role="progressbar" :aria-label="t('ai.usage.title')" aria-valuemin="0" aria-valuemax="100" :aria-valuenow="Math.round(used * 100)"><div class="h-full rounded-pill" :class="usage.data.value.budget_reached ? 'bg-danger' : used >= 0.8 ? 'bg-warning' : 'bg-indigo'" :style="{ width: `${used * 100}%` }" /></div>
          <UiAlert v-if="usage.data.value.budget_reached" class="mt-3" tone="danger">{{ t('ai.usage.reached') }}</UiAlert>
        </div>
        <UiErrorState v-else-if="usage.error.value" compact :message="t('errors.generic')" @retry="usage.refresh()" />
        <div v-else class="p-4"><UiSkeleton class="h-10" /></div>
        <SettingsRow :label="t('ai.usage.budget')" :hint="t('ai.usage.budgetHint')" auto><UiInput v-model="f.budget" class="w-full md:w-32" inputmode="decimal" dir="ltr" prefix="USD" :placeholder="String(AI_DEFAULT_BUDGET / 1_000_000)" :label="t('ai.usage.budget')" hide-label :error="errors.budget ? t('ai.errors.budget') : undefined" :disabled="off" /></SettingsRow>
        <UiTable v-if="usageRows.length" class="border-0" :caption="t('ai.usage.title')" :columns="usageColumns" :rows="usageRows">
          <template #cell-feature="{ row }">{{ t(`ai.usage.features.${row.feature}`) }}</template>
          <template #cell-calls="{ row }">{{ formatNumber(row.calls ?? 0, locale) }}<template v-if="row.audio_seconds"> · {{ t('ai.usage.minutes', { n: formatNumber(Math.ceil(row.audio_seconds / 60), locale) }, Math.ceil(row.audio_seconds / 60)) }}</template></template>
          <template #cell-cost="{ row }"><bdi>{{ usd(row.cost_micros) }}</bdi></template>
        </UiTable>
      </SettingsCard>
      <AiReview v-if="agent" v-model="reviewing" @learned="knowledgeKey++" />
      <AiActionsLog v-if="agent" v-model="log" />
    </template>

    <template v-if="agent && f" #aside>
      <SettingsCard :title="t('ai.try.title')" :description="t('ai.try.sub')" padded>
        <form class="flex flex-col gap-2.5" @submit.prevent="ask"><UiInput v-model="question" :label="t('ai.try.ask')" hide-label :placeholder="t('ai.try.ask')" maxlength="1000" dir="auto" /><UiButton size="sm" variant="secondary" type="submit" :disabled="!question.trim()" :loading="busy === 'ask'">{{ t('ai.try.run') }}</UiButton></form>
        <div v-if="pieces" class="mt-3" role="status">
          <p v-if="!pieces.length" class="text-caption text-warning">{{ t('ai.try.none') }}</p>
          <ul v-else class="flex flex-col gap-2.5"><li v-for="p in pieces.slice(0, 3)" :key="p.id" class="rounded-control bg-surface-sunken px-3 py-2 text-caption"><p class="font-semibold"><bdi>{{ p.title }}</bdi></p><p class="mt-0.5 line-clamp-4 break-words" dir="auto">{{ p.content }}</p></li></ul>
        </div>
      </SettingsCard>
      <SettingsCard :title="t('ai.never.title')" padded>
        <ul class="flex flex-col gap-2 text-caption text-soft"><li v-for="n in ([1, 2, 3, 4] as const)" :key="n" class="flex gap-2"><UiIcon name="x" :size="13" class="mt-0.5 shrink-0 text-danger" /><span>{{ t(`ai.never.n${n}`) }}</span></li></ul>
      </SettingsCard>
    </template>
  </SettingsFrame>
</template>
