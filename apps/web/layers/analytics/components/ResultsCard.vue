<script setup lang="ts">
import { change, pct } from '../utils/results'

/** Home: the pilot's promise at a glance (refusals and confirmations, before → after). Hidden until there is a before and an after. */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()

const { data } = useAsyncData(
  () => `results-card:${session.workspaceId}`,
  async () => {
    if (!can('analytics.reports.view')) return null
    try {
      return (await call(useApi().GET('/analytics/pilot', { params: inWorkspace() }))).data ?? null
    } catch {
      return null
    }
  },
  { watch: [() => session.workspaceId, () => can('analytics.reports.view')] },
)

const show = computed(() => !!data.value?.baseline && !!data.value?.after)
const tiles = computed(() => (['refusal', 'confirmation'] as const).map((m) => ({
  id: m,
  before: pct((data.value?.baseline?.rates as Record<string, number | null> | undefined)?.[m] ?? null, locale.value),
  after: pct((data.value?.after?.rates as Record<string, number | null> | undefined)?.[m] ?? null, locale.value),
  change: change(data.value?.change?.[m], m, locale.value),
})))
const direction = (sign: number) => (sign > 0 ? 'up' : sign < 0 ? 'down' : 'flat')
</script>

<template>
  <UiCard v-if="show" :title="t('results.cardTitle')" :description="t('results.cardSub')">
    <template #help><UiHelp :title="t('help.results.title')" :text="t('help.results.body')" :href="helpUrl('results-measured', locale)" /></template>
    <template #actions><UiButton to="/results" size="sm" variant="secondary">{{ t('results.see') }}<UiIcon name="chevronRight" :size="16" /></UiButton></template>
    <div class="grid gap-3 sm:grid-cols-2">
      <UiStat
        v-for="tile in tiles"
        :key="tile.id"
        :label="t(`results.metric.${tile.id}`)"
        :value="tile.after"
        :delta="t('results.points', { n: tile.change.text })"
        :delta-tone="tile.change.tone"
        :delta-direction="direction(tile.change.sign)"
        :hint="t('results.wasRate', { v: tile.before })"
      />
    </div>
  </UiCard>
</template>
