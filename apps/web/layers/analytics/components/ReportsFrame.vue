<script setup lang="ts">
import type { HelpTopic } from '~/utils/help'
import { reportTabs, type ReportId } from '../utils/tabs'

/**
 * The frame of every report (W20 to W29, W34, W35): the page title with the report's filters and its spreadsheet, the reports
 * as one strip of tabs, a line that says what is counted and for which days, then the report. `#aside` is the end panel (on a
 * phone the page shows the same content in its own place: see `phone` in the pages).
 *
 *   <ReportsFrame report="funnel" export-as="funnel" :sub="t('reports.sub.funnel')" comparable>
 *     <template #filters>…chips…</template> …the report…
 *   </ReportsFrame>
 *
 * Tabs show what this member may open; someone who only sees their own numbers gets the one page they have.
 */
const props = withDefaults(defineProps<{
  report: ReportId
  sub?: string
  /** The report has a period (a chip, and its days in the line under the tabs). */
  ranged?: boolean
  comparable?: boolean
  /** The most days this report covers. */
  maxDays?: number
  /** The time zone the API counts this report's days in, where it isn't the workspace's. */
  zone?: string
  help?: HelpTopic
  helpLabel?: string
  /** Which spreadsheet the API has for this report. None: no button. */
  exportAs?: 'dashboard' | 'funnel' | 'agents' | 'campaigns' | 'costs'
  exportExtra?: { by?: 'source' | 'governorate' | 'courier' | 'agent' | 'branch'; source?: string }
  asideLabel?: string
}>(), { sub: undefined, ranged: true, comparable: false, maxDays: undefined, zone: undefined, help: 'reports', helpLabel: undefined, exportAs: undefined, exportExtra: undefined, asideLabel: undefined })
const asideOpen = defineModel<boolean>('asideOpen', { default: false })

const { t, te, locale } = useI18n()
const { can } = usePermissions()
const { view } = useFeatures()
const { range, before, whole, shortened, timeZone } = useReportRange({ max: props.maxDays })
const { exporting, download } = useReportExport()
useHead({ title: () => `${t(`reports.tabs.${props.report}`)} · ${t('reports.title')} · ${t('brand.name')}` })

const tabs = computed(() => reportTabs(can, view).map((x) => ({ ...x, label: t(`reports.tabs.${x.id}`) })))
const { day } = useReportText()
// the sentence goes on with the days: it doesn't stop before them
const about = computed(() => (props.ranged ? props.sub?.replace(/\.$/, '') : props.sub))
const span = (r: { from: string; to: string }) => (r.from === r.to ? day(r.from, 'medium') : t('reports.range.span', { from: day(r.from, r.from.slice(0, 4) === r.to.slice(0, 4) ? 'short' : 'medium'), to: day(r.to, 'medium') }))
const days = computed(() => span(range.value))
const counted = computed(() => props.zone ?? timeZone.value)
const zoneText = computed(() => t('reports.range.zone', { zone: te(`reports.zones.${counted.value}`) ? t(`reports.zones.${counted.value}`) : counted.value.split('/').pop()!.replaceAll('_', ' '), offset: zoneOffsetLabel(counted.value) }))
// which days a change is against; where amounts are compared (profit), that today isn't in them
const against = computed(() => (props.ranged && props.comparable && before.value ? t(props.report !== 'profit' || whole.value?.to === range.value.to ? 'reports.compare.with' : 'reports.compare.withoutToday', { days: span(before.value) }) : ''))
const exportable = computed(() => !!props.exportAs && can('analytics.reports.view'))
</script>

<template>
  <UiFrame v-model:aside-open="asideOpen" :title="t('reports.title')" :aside-label="asideLabel">
    <template #topbar>
      <!-- on a phone: the title and the download on one line, the chips on the next -->
      <div v-if="ranged || $slots.filters" class="relative flex items-center gap-2 max-md:order-last max-md:-mx-4 max-md:w-[calc(100%+2rem)] max-md:overflow-x-auto max-md:px-4 max-md:py-1 max-md:[scrollbar-width:none] md:ms-auto md:flex-wrap md:justify-end">
        <ReportRange v-if="ranged" :max="maxDays" :comparable="comparable" />
        <slot name="filters" />
      </div>
      <span v-else class="ms-auto max-md:hidden" />
      <slot name="actions" />
      <!-- the spreadsheet holds every row of the report: owners and supervisors only -->
      <UiButton v-if="exportable" size="sm" variant="secondary" class="max-md:ms-auto" :loading="exporting" :aria-label="t('reports.export')" @click="download(exportAs!, ranged ? range : null, exportExtra)">
        <UiIcon name="download" :size="14" /><span class="max-md:sr-only">{{ t('reports.export') }}</span>
      </UiButton>
    </template>

    <UiTabs v-if="tabs.length > 1" :model-value="report" :tabs="tabs" :label="t('reports.tabsLabel')" class="sticky top-0 z-sticky shrink-0 bg-surface px-gutter" />
    <div class="flex-1 bg-surface px-gutter py-4 md:bg-surface-page" data-report>
      <div class="mb-3.5 flex flex-wrap items-center gap-x-3 gap-y-2 text-caption text-muted">
        <slot name="before" />
        <p v-if="sub" class="min-w-0 flex-1 basis-80">
          {{ about }}<template v-if="ranged"> · <bdi>{{ days }}</bdi> · {{ zoneText }}</template><template v-if="against"> · {{ against }}</template>
          <span v-if="shortened" class="block text-warning">{{ t('reports.range.shortened', { n: maxDays }) }}</span>
        </p>
        <a :href="helpUrl(help, locale)" target="_blank" rel="noopener" class="relative ms-auto inline-flex shrink-0 items-center gap-1.5 text-indigo max-md:ms-0 hit-44 hover:underline"><UiIcon name="book" :size="14" />{{ helpLabel ?? t('reports.howItWorks') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
      </div>
      <slot />
    </div>

    <template v-if="$slots.aside" #aside><slot name="aside" /></template>
  </UiFrame>
</template>
