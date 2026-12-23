<script setup lang="ts">
import type { TableColumn } from '../../../ui/components/UiTable.vue'
import type { components } from '~/types/api'
import { RISK_RULES, riskWeights, signed, thresholdOk, weightOk, type RiskRule } from '../../utils/risk'

/** S15, refusal risk: the line orders are flagged from and the points of each rule. Saving scores open orders again. */
type RiskSettings = components['schemas']['RiskSettings']
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
useHead({ title: () => `${t('settingsNav.risk')} · ${t('brand.name')}` })
const canManage = computed(() => can('risk.settings.manage'))

const { data, status, error, refresh } = useAsyncData(
  () => `risk-settings:${session.workspaceId}`,
  async () => (await call(useApi().GET('/risk/settings', { params: inWorkspace() }))).data ?? null,
  { watch: [() => session.workspaceId] },
)
const problem = computed(() => { const e: unknown = error.value?.cause ?? error.value; return e instanceof ApiError ? e : null })
// one flat form, so the save bar counts every rule on its own
const flat = (s: RiskSettings) => ({ threshold: s.threshold, ...riskWeights(s.weights) })
const form = useSettingsDraft(() => (data.value ? flat(data.value) : null))
const draft = form.draft
const saved = computed(() => riskWeights(data.value?.weights))
const defaults = computed(() => riskWeights(data.value?.defaults.weights))
const defaultThreshold = computed(() => data.value?.defaults.threshold ?? 70)
const weights = computed(() => riskWeights(draft.value ?? {}))
const changedRules = computed(() => RISK_RULES.filter((r) => draft.value?.[r] !== defaults.value[r]))
const valid = computed(() => !!draft.value && thresholdOk(draft.value.threshold) && RISK_RULES.every((r) => weightOk(draft.value![r])))
const rows = RISK_RULES.map((id) => ({ id }))
const columns = computed<TableColumn[]>(() => [
  { id: 'rule', label: t('risk.rule'), primary: true },
  { id: 'default', label: t('risk.default'), numeric: true, class: 'md:w-20' },
  { id: 'points', label: t('risk.points'), align: 'end', class: 'md:w-52' },
])
// an emptied number field hands over '' : not a number, so the row says so
const number = (v: string | number): number => (String(v).trim() === '' ? NaN : Number(v))
const shown = (v: number | undefined) => (v === undefined || Number.isNaN(v) ? '' : String(v))
const resetAll = () => { if (draft.value) Object.assign(draft.value, defaults.value) }

const { busy, run } = useSettingsAction()
async function save() {
  if (!valid.value || !draft.value) return
  const { threshold, ...rest } = form.patch()
  await run('save', async () => {
    const res = await call(useApi().PUT('/risk/settings', { params: inWorkspace(), body: { ...(threshold === undefined ? {} : { threshold }), ...(Object.keys(rest).length ? { weights: rest } : {}) } }))
    if (res.data) { data.value = res.data; form.commit(flat(res.data)) }
  }, t('risk.saved'))
}
const inputClass = 'h-9 w-20 rounded-control border bg-surface px-2.5 text-end text-body tabular-nums outline-none focus:border-indigo focus:shadow-focus disabled:bg-surface-sunken disabled:text-muted max-md:h-11 max-md:text-base'
</script>

<template>
  <SettingsFrame :title="t('risk.title')" :subtitle="t('riskPage.sub')" feature="risk" permission="risk.settings.view" :dirty="draft && canManage ? form.changes.value : undefined" :saving="busy === 'save'" :invalid="!valid" :save-label="t('risk.save')" @save="save" @discard="form.reset()">
    <template v-if="error">
      <UiEmptyState v-if="problem?.status === 404" icon="alert" :title="t('risk.unavailable.title')" :body="t('risk.unavailable.body')" />
      <UiErrorState v-else :message="t(problem ? problemMessageKey(problem.problem) : 'errors.generic')" :request-id="problem?.problem.requestId" :retrying="status === 'pending'" @retry="refresh()" />
    </template>
    <template v-else-if="!draft"><UiSkeleton class="h-32" /><UiSkeleton class="h-96" /></template>
    <template v-else>
      <UiAlert v-if="!canManage" tone="info">{{ t('risk.readOnly') }}</UiAlert>
      <SettingsCard :title="t('risk.threshold')" :description="t('risk.thresholdHint')" padded>
        <div class="flex items-center gap-4">
          <input v-model.number="draft.threshold" type="range" min="1" max="100" class="h-9 min-w-0 flex-1 accent-indigo" :disabled="!canManage" :aria-label="t('risk.threshold')" :aria-valuetext="String(draft.threshold)">
          <input :value="shown(draft.threshold)" type="number" min="1" max="100" step="1" dir="ltr" :disabled="!canManage" :aria-label="t('riskPage.thresholdNumber')" :aria-invalid="!thresholdOk(draft.threshold)" :class="[inputClass, thresholdOk(draft.threshold) ? 'border-line-strong' : 'border-danger']" @input="draft.threshold = number(($event.target as HTMLInputElement).value)">
        </div>
        <p v-if="!thresholdOk(draft.threshold)" role="alert" class="mt-1 text-caption text-danger">{{ t('risk.thresholdRange') }}</p>
        <div class="mt-1 flex justify-between gap-3 pe-24 text-caption text-muted"><span>{{ t('riskPage.all') }}</span><span class="max-md:hidden">{{ t('riskPage.default', { n: defaultThreshold }) }}</span><span>{{ t('riskPage.none') }}</span></div>
      </SettingsCard>

      <SettingsCard :title="t('risk.rules')" :description="t('riskPage.rulesSub')">
        <template v-if="canManage && changedRules.length" #actions><UiButton size="sm" variant="ghost" @click="resetAll">{{ t('riskPage.resetAll') }}</UiButton></template>
        <UiTable class="border-0" :caption="t('risk.rules')" :columns="columns" :rows="rows" row-key="id">
          <template #cell-rule="{ row }"><span class="font-medium">{{ t(`risk.rule_.${row.id}.label`) }}</span><span class="block text-caption font-normal text-muted">{{ t(`risk.rule_.${row.id}.hint`) }}</span></template>
          <template #cell-default="{ row }"><span class="text-muted" dir="ltr">{{ signed(defaults[row.id as RiskRule]) }}</span></template>
          <template #cell-points="{ row }">
            <div class="flex items-center justify-end gap-2.5 max-md:flex-col-reverse max-md:items-end max-md:gap-1">
              <button v-if="canManage && draft[row.id] !== defaults[row.id]" type="button" class="relative text-caption text-indigo hit-44 hover:underline" :aria-label="`${t('risk.reset')}: ${t(`risk.rule_.${row.id}.label`)}`" @click="draft[row.id] = defaults[row.id]">{{ t('risk.reset') }}</button>
              <input
                :value="shown(draft[row.id])" type="number" min="-50" max="50" step="1" dir="ltr" :disabled="!canManage" :aria-label="t('riskPage.pointsFor', { rule: t(`risk.rule_.${row.id}.label`) })" :aria-invalid="!weightOk(draft[row.id])"
                :class="[inputClass, !weightOk(draft[row.id]) ? 'border-danger' : draft[row.id] !== defaults[row.id] ? 'border-indigo' : 'border-line-strong']" @input="draft[row.id] = number(($event.target as HTMLInputElement).value)"
              >
            </div>
            <p v-if="!weightOk(draft[row.id])" role="alert" class="mt-1 text-end text-caption text-danger">{{ t('risk.range') }}</p>
          </template>
        </UiTable>
        <template #footer>{{ t('riskPage.legend') }}</template>
      </SettingsCard>
    </template>
    <template v-if="draft && !error" #aside>
      <RiskTryOrder v-if="can('orders.orders.view')" :saved="saved" :weights="valid ? weights : saved" :threshold="thresholdOk(draft.threshold) ? draft.threshold : (data?.threshold ?? 70)" />
      <SettingsNotes :title="t('riskPage.how')" :items="[t('riskPage.how1'), t('riskPage.how2'), t('riskPage.how3')]" :href="helpUrl('refusal-risk', locale)" />
    </template>
  </SettingsFrame>
</template>
