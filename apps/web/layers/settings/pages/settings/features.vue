<script setup lang="ts">
import type { SettingsColumn } from '../../utils/phoneTable'
import { featureLists, type FeatureRow } from '../../utils/featureLists'

/**
 * S30, what this workspace has: the features that are on (and which the team sees), the ones coming, and the ones in a
 * bigger plan. Hiding is display only: rules keep running and nothing is deleted.
 */
const { t, te, locale } = useI18n()
const { can } = usePermissions()
const features = useFeatures()
const session = useSessionStore()
useHead({ title: () => `${t('settingsNav.features')} · ${t('brand.name')}` })
const canHide = computed(() => can('workspace.workspace.update'))
const billing = computed(() => features.enabled('billing') && can('billing.subscription.view'))
const owner = computed(() => session.workspace?.role === 'owner')
const { busy, tellMe, askOwner, hide } = useFeatureList()

const lists = computed(() => featureLists(features.details.value, (id) => te(`featuresPage.names.${id}`)))
// one hidden from the team is not listed for the team; who can change it always sees it
const on = computed(() => lists.value.on.filter((r) => canHide.value || !hiddenFromMe(r, session.workspace?.role)))
const none = computed(() => !on.value.length && !lists.value.soon.length && !lists.value.locked.length)
const hidden = computed(() => lists.value.on.filter((r) => r.hiddenForTeam))
const fresh = computed(() => lists.value.on.filter((r) => featureIsNew(r)))
const name = (id: string) => t(`featuresPage.names.${id}`)
const { data: plan } = useAsyncData(() => `features-plan:${session.workspaceId}:${billing.value}`, async () => {
  if (!billing.value) return null
  try { return (await call(useApi().GET('/billing/subscription', { params: inWorkspace() }))).data ?? null } catch { return null }
}, { watch: [billing, () => session.workspaceId] })
const planName = computed(() => { const p = plan.value?.plan; return p ? p.names?.[locale.value === 'ar' ? 'ar' : 'en'] ?? p.name : null })

const onColumns = computed<SettingsColumn[]>(() => [{ id: 'feature', label: t('featuresPage.feature'), primary: true }, { id: 'state', phone: 'none', label: t('featuresPage.state') }, ...(canHide.value ? [{ id: 'team', phone: 'end' as const, label: t('featuresPage.team'), align: 'end' as const }] : [])])
const soonColumns = computed<SettingsColumn[]>(() => [{ id: 'feature', label: t('featuresPage.feature'), primary: true }, { id: 'expected', phone: 'none', label: t('featuresPage.expected') }, { id: 'tell', label: t('featuresPage.tell'), hideLabel: true, align: 'end' }])
/** The locked features' plan, named as on the pricing page. */
const nameOf = (r: FeatureRow) => planLabel({ name: r.planNames?.en ?? r.planNames?.ar ?? r.plan ?? '', names: r.planNames }, locale.value)
const lockedColumns = computed<SettingsColumn[]>(() => [{ id: 'feature', label: t('featuresPage.feature'), primary: true }, { id: 'plan', phone: 'none', label: t('featuresPage.plan') }, { id: 'ask', label: t('featuresPage.ask'), hideLabel: true, align: 'end' }])
const state = (r: FeatureRow): { tone: 'ok' | 'info' | 'warn'; label: string } => {
  if (r.until) return { tone: 'warn', label: `${r.badge ? `${t(`featuresPage.badge.${r.badge}`)} · ` : ''}${t('discounts.until', { date: formatDate(r.until, locale.value, 'short') })}` }
  if (r.badge) return { tone: 'info', label: t(`featuresPage.badge.${r.badge}`) }
  return featureIsNew(r) ? { tone: 'info', label: t('featuresPage.new') } : { tone: 'ok', label: t('featuresPage.on') }
}
</script>

<template>
  <SettingsFrame :title="t('settingsNav.features')" :subtitle="t('featuresPage.sub')">
    <template v-if="!features.loaded.value"><UiSkeleton class="h-20" /><UiSkeleton class="h-96" /></template>
    <UiEmptyState v-else-if="none" icon="flag" :title="t('featuresPage.noneTitle')" :body="t('featuresPage.noneBody')"><UiButton size="sm" variant="secondary" @click="features.refresh()">{{ t('featuresPage.again') }}</UiButton></UiEmptyState>
    <template v-else>
      <SettingsCard>
        <SettingsRow :label="planName ? t('featuresPage.planTitle', { plan: planName }) : t('featuresPage.yours')" :hint="t('featuresPage.planSub', { n: formatNumber(on.length, locale) }, on.length)" inline>
          <UiButton v-if="billing" size="sm" variant="secondary" to="/settings/billing/plan">{{ t('featuresPage.change') }}</UiButton>
        </SettingsRow>
      </SettingsCard>

      <SettingsCard v-if="on.length" :title="t('featuresPage.onTitle')" :description="canHide ? t('settingsUi.savedAtOnce') : undefined">
        <SettingsTable :caption="t('featuresPage.onTitle')" :columns="onColumns" :rows="on" :stack-below="440">
          <template #cell-feature="{ row }"><span class="font-medium">{{ name(row.id) }}</span><span class="block text-caption font-normal text-muted">{{ t(`featuresPage.about.${row.id}`) }}</span></template>
          <template #phone-feature="{ row }"><span class="flex flex-wrap items-center gap-x-1.5 gap-y-1">{{ name(row.id) }}<UiChip :tone="state(row).tone">{{ state(row).label }}</UiChip></span><span class="block text-caption font-normal text-muted">{{ t(`featuresPage.about.${row.id}`) }}<template v-if="row.hiddenForTeam"> · {{ t('featuresPage.hidden') }}</template></span></template>
          <template #cell-state="{ row }"><UiChip :tone="state(row).tone">{{ state(row).label }}</UiChip></template>
          <template #cell-team="{ row }">
            <span v-if="row.canHide" class="flex items-center justify-end gap-2"><span v-if="row.hiddenForTeam" class="text-caption text-muted max-md:hidden">{{ t('featuresPage.hidden') }}</span><UiSwitch :model-value="!row.hiddenForTeam" :label="t('featuresPage.teamSees', { name: name(row.id) })" hide-label :loading="busy === `hide:${row.id}`" @update:model-value="hide(row.id, !$event)" /></span>
            <span v-else class="text-caption text-muted">{{ t('featuresPage.always') }}</span>
          </template>
        </SettingsTable>
      </SettingsCard>

      <SettingsCard v-if="lists.soon.length" :title="t('featuresPage.soonTitle')" :description="t('featuresPage.soonSub')">
        <SettingsTable :caption="t('featuresPage.soonTitle')" :columns="soonColumns" :rows="lists.soon" :stack-below="440">
          <template #cell-feature="{ row }"><span class="font-medium">{{ name(row.id) }}</span><span class="block text-caption font-normal text-muted">{{ t(`featuresPage.about.${row.id}`) }}</span></template>
          <template #phone-feature="{ row }">{{ name(row.id) }}<span class="block text-caption font-normal text-muted">{{ t(`featuresPage.about.${row.id}`) }} · {{ row.expected ? formatDate(row.expected, locale, 'short') : t('featuresPage.noDate') }}</span></template>
          <template #cell-expected="{ row }"><UiChip>{{ row.expected ? formatDate(row.expected, locale, 'short') : t('featuresPage.noDate') }}</UiChip></template>
          <template #cell-tell="{ row }"><span v-if="row.notify" class="inline-flex items-center gap-1 text-caption font-medium text-success"><UiIcon name="check" :size="14" />{{ t('featuresPage.willTell') }}</span><UiButton v-else size="sm" variant="secondary" :aria-label="`${t('featuresPage.tell')}: ${name(row.id)}`" :loading="busy === `tell:${row.id}`" @click="tellMe(row.id)">{{ t('featuresPage.tell') }}</UiButton></template>
        </SettingsTable>
      </SettingsCard>

      <SettingsCard v-for="g in lists.locked" :key="g.plan ?? ''" :title="g.plan ? t('featuresPage.lockedTitle', { plan: nameOf(g.rows[0]!) }) : t('featuresPage.lockedAny')">
        <template v-if="billing" #actions><UiButton size="sm" to="/settings/billing/plan">{{ g.plan ? t('featuresPage.see', { plan: nameOf(g.rows[0]!) }) : t('settingsUi.seePlans') }}</UiButton></template>
        <SettingsTable :caption="t('featuresPage.lockedAny')" :columns="lockedColumns" :rows="g.rows">
          <template #cell-feature="{ row }"><span class="font-medium">{{ name(row.id) }}</span><span class="block text-caption font-normal text-muted">{{ t(`featuresPage.about.${row.id}`) }}</span></template>
          <template #cell-plan="{ row }"><UiChip icon="lock">{{ nameOf(row) || '—' }}</UiChip></template>
          <template #cell-ask="{ row }"><span v-if="owner" /><span v-else-if="row.upgradeRequested" class="inline-flex items-center gap-1 text-caption font-medium text-success"><UiIcon name="check" :size="14" />{{ t('featuresPage.asked') }}</span><UiButton v-else size="sm" variant="secondary" :aria-label="`${t('featuresPage.ask')}: ${name(row.id)}`" :loading="busy === `ask:${row.id}`" @click="askOwner(row.id)">{{ t('featuresPage.ask') }}</UiButton></template>
        </SettingsTable>
      </SettingsCard>
    </template>
    <template v-if="features.loaded.value && !none" #aside>
      <SettingsNotes :title="t('riskPage.how')" :items="[t('featuresPage.how1'), t('featuresPage.how2'), t('featuresPage.how3')]" />
      <SettingsCard v-if="hidden.length" :title="t('featuresPage.hiddenTitle')" padded>
        <ul class="flex flex-col gap-1.5 text-caption font-medium"><li v-for="r in hidden" :key="r.id">{{ name(r.id) }}</li></ul>
        <p class="mt-2.5 text-caption text-muted">{{ t('featuresPage.hiddenNote') }}</p>
      </SettingsCard>
      <SettingsCard v-if="fresh.length" :title="t('featuresPage.lately')" padded><SettingsFacts :facts="fresh.map((r) => ({ label: name(r.id), value: r.newSince ? formatDate(r.newSince, locale, 'short') : null }))" /></SettingsCard>
    </template>
  </SettingsFrame>
</template>
