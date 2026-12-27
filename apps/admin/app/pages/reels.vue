<script setup lang="ts">
import type { components } from '~/types/api'

/** Which reel or post brings people from trik.chat to its WhatsApp button (#177), and the link for the next one. Totals only: nobody is followed. */
type Visits = components['schemas']['AdminSiteVisits']
type Source = Visits['sources'][number]

const { t, locale } = useI18n()
const api = useAdminApi()
const { num } = useWhen()
const desk = useDesk()
useHead({ title: () => `${t('nav.reels')} · Trik HQ` })

const data = ref<Visits | null>(null)
const failed = ref(false)
const loading = ref(false)
const days = ref('7')
const periods = computed(() => ['7', '30'].map((d) => ({ value: d, label: t('wa.lastDays', { n: d }, Number(d)) })))
let run = 0
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  const mine = ++run
  if (!quiet) loading.value = true
  failed.value = false
  try {
    const res = (await adminCall(() => api.GET('/admin/site-visits', { params: { query: { days: Number(days.value) as 7 | 30 } } }))).data
    if (mine === run) data.value = res
  } catch {
    if (mine === run && !quiet) failed.value = true
  } finally {
    if (mine === run) loading.value = false
  }
}
useLive('reels', () => load('quiet'), { gap: 10_000 })
onMounted(load)
watch(days, () => {
  data.value = null // never last week's numbers under "Last 30 days"
  void load()
})

const percent = (r: { visits: number; whatsapp: number }) => formatPercent(pressRate(r), locale.value)
const names = computed(() => (data.value?.sources ?? []).flatMap((s) => (s.source ? [s.source] : [])))
const columns = computed<HqColumn[]>(() => [
  { id: 'source', label: t('reels.link'), primary: true },
  { id: 'visits', label: t('reels.visits'), numeric: true },
  { id: 'pages', label: t('reels.pages'), numeric: true },
  { id: 'whatsapp', label: t('reels.whatsapp'), numeric: true },
  { id: 'rate', label: t('reels.rate'), numeric: true },
])
const title = (s: Source) => s.source ?? t(`reels.kinds.${s.kind}`)
/** the number keeps its place after a label that ends in Latin letters (U+2068 … U+2069, as HqRow) */
const fact = (label: 'visits' | 'pages' | 'whatsapp', n: number) => `${t(`reels.${label}`)}: \u2068${num(n)}\u2069`
const making = ref(false)
</script>

<template>
  <UiFrame :title="t('nav.reels')">
    <template #topbar><HqSub>{{ t('reels.sub') }}</HqSub><div class="ms-auto"><HqFilter v-model="days" :label="t('wa.period')" :options="periods" sticky end /></div></template>
    <div class="flex flex-col gap-4 px-gutter py-5">
      <div v-if="!failed" class="grid grid-cols-2 gap-3 lg:grid-cols-4" :aria-busy="!data || undefined">
        <UiKpi :label="t('reels.visits')" :value="data ? data.totals.visits : null" :hint="t('wa.lastDays', { n: days }, Number(days))" :loading="!data" />
        <UiKpi :label="t('reels.pages')" :value="data ? data.totals.pages : null" :hint="t('reels.pagesHint')" :loading="!data" />
        <UiKpi :label="t('reels.whatsapp')" :value="data ? data.totals.whatsapp : null" :hint="t('reels.whatsappHint')" :loading="!data" />
        <UiKpi :label="t('reels.rate')" :value="data ? percent(data.totals) : null" :hint="t('reels.rateHint')" :loading="!data" />
      </div>
      <HqCard :title="t('reels.table')" :sub="data?.totals.sources ? t('reels.count', { n: num(data.totals.sources) }, data.totals.sources) : undefined" flush>
        <div class="min-w-0">
          <HqTable :caption="t('reels.table')" :columns="columns" :rows="data?.sources ?? []" :row-key="(s) => s.source ?? s.kind" :stack-below="640" :loading="!data && !failed" :error="failed" :skeleton-rows="4" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :code="!!row.source" :title="title(row)" :end="percent(row)" :lines="[fact('visits', row.visits), fact('whatsapp', row.whatsapp), fact('pages', row.pages)]" /></template>
            <template #cell-source="{ row }"><HqCode v-if="row.source" :value="row.source" /><template v-else>{{ title(row) }}<span class="block text-caption font-normal text-muted">{{ t(`reels.kindHints.${row.kind}`) }}</span></template></template>
            <template #cell-visits="{ row }">{{ num(row.visits) }}</template>
            <template #cell-pages="{ row }">{{ num(row.pages) }}</template>
            <template #cell-whatsapp="{ row }">{{ num(row.whatsapp) }}</template>
            <template #cell-rate="{ row }"><bdi>{{ percent(row) }}</bdi></template>
            <template #empty><UiEmptyState icon="link" :title="t('reels.empty')" :body="t('reels.emptyBody')" /></template>
            <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load" /></template>
          </HqTable>
        </div>
        <template #footer>{{ t('reels.how') }}</template>
      </HqCard>
    </div>
    <UiBottomBar v-if="!desk" :label="t('reels.make.short')"><UiButton data-new-link @click="making = true"><UiIcon name="link" :size="16" />{{ t('reels.make.short') }}</UiButton></UiBottomBar>
    <template v-if="desk" #aside><div class="p-3.5"><HqCard :title="t('reels.make.title')"><ReelLink :used="names" /></HqCard></div></template>
    <UiSheet v-model="making" :title="t('reels.make.title')"><ReelLink v-if="making" :used="names" /></UiSheet>
  </UiFrame>
</template>
