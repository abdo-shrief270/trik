<script setup lang="ts">
import type { HelpTopic } from '~/utils/help'
import type { TabItem } from '../../ui/components/UiTabs.vue'

/**
 * The frame of the reports area (#140–#145): the page title, the reports as tabs, then the period and the
 * spreadsheet button of the report on screen.
 *
 *   <ReportsFrame report="funnel" :export-extra="{ by }"> …the report… <template #filters>…</template></ReportsFrame>
 *
 * Someone who only sees their own numbers (`analytics.performance.view`) gets the one tab they can open.
 */
type Report = 'dashboard' | 'funnel' | 'agents' | 'campaigns' | 'costs'
const props = withDefaults(defineProps<{
  report: Report
  /** The report has a period (the dashboard has its own three). */
  ranged?: boolean
  /** A sub-page of a report (a campaign's results): a back link and its own title instead of the tabs. */
  backTo?: string
  title?: string
  subtitle?: string
  help?: HelpTopic
  exportExtra?: { by?: 'source' | 'governorate' | 'courier' | 'agent'; source?: string }
  /** No spreadsheet for this page. */
  noExport?: boolean
}>(), { ranged: true, backTo: undefined, title: undefined, subtitle: undefined, help: 'reports', exportExtra: undefined, noExport: false })

const { t, locale } = useI18n()
const { can } = usePermissions()
const { range } = useReportRange()
const { exporting, download } = useReportExport()
useHead({ title: () => `${props.title ?? t(`reports.tabs.${props.report}`)} · ${t('reports.title')} · ${t('brand.name')}` })

const all = computed(() => can('analytics.reports.view'))
const tabs = computed<TabItem[]>(() => [
  ...(all.value ? [{ id: 'dashboard', label: t('reports.tabs.dashboard'), to: '/reports' }, { id: 'funnel', label: t('reports.tabs.funnel'), to: '/reports/funnel' }] : []),
  ...(can('analytics.performance.view') || all.value ? [{ id: 'agents', label: t('reports.tabs.agents'), to: '/reports/agents' }] : []),
  ...(all.value ? [{ id: 'campaigns', label: t('reports.tabs.campaigns'), to: '/reports/campaigns' }, { id: 'costs', label: t('reports.tabs.costs'), to: '/reports/costs' }] : []),
])
</script>

<template>
  <UiPage width="wide">
    <UiPageHeader
      :title="title ?? t('reports.title')"
      :subtitle="subtitle ?? t(`reports.sub.${report}`)"
      :back-to="backTo"
      :back-label="backTo ? t(`reports.tabs.${report}`) : undefined"
      :help-href="helpUrl(help, locale)"
    >
      <template #actions>
        <slot name="actions" />
        <!-- the spreadsheet holds every row of the report: owners and supervisors only -->
        <UiButton v-if="!noExport && all" variant="secondary" :loading="exporting" @click="download(report, ranged ? range : null, exportExtra)">
          <UiIcon name="download" :size="16" />{{ t('reports.export') }}
        </UiButton>
      </template>
    </UiPageHeader>

    <UiTabs v-if="!backTo && tabs.length > 1" :tabs="tabs" :label="t('reports.tabsLabel')" class="mb-6" />

    <div v-if="ranged || $slots.filters" class="mb-6 flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
      <ReportRange v-if="ranged" class="max-sm:w-full" />
      <div v-if="$slots.filters" class="flex flex-wrap items-end gap-2 max-sm:w-full"><slot name="filters" /></div>
    </div>

    <slot />
  </UiPage>
</template>
