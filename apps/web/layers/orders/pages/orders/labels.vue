<script setup lang="ts">
import { labelIds, labelOf, type Label } from '../../utils/labels'

/**
 * Courier labels to print (C6, #195): /orders/labels?ids=…, one 100 × 150 mm label per page, true size, always black
 * on white. "Print" uses the browser; "Download PDF" is the API's file: the courier's own labels where it has them.
 */
definePageMeta({ layout: false })
const { t, locale } = useI18n()
const route = useRoute()
const toast = useToast()
const session = useSessionStore()
const { can, loaded: permsLoaded } = usePermissions()
const { view, pending: featuresPending } = useFeatures()
const { timeZone } = useWorkspaceSettings()
const { active: numbers } = useWhatsAppNumbers()
const governorates = useGovernorates()
const explain = useReturnError()
useHead({ title: () => `${t('labels.title')} · ${t('brand.name')}` })

const ready = computed(() => permsLoaded.value && !featuresPending.value)
const allowed = computed(() => view('couriers') === 'on' && can('couriers.shipments.create') && can('orders.orders.view'))
const ids = computed(() => labelIds(route.query.ids))
const orders = useOrdersById(() => (ready.value && allowed.value && session.workspaceId ? ids.value : []))
const words = computed(() => ({ building: t('order.building'), floor: t('order.floor'), apartment: t('orders.apartment'), comma: locale.value === 'ar' ? '، ' : ', ' }))
const all = computed<Label[]>(() => ids.value.map((id) => orders.get(id)).filter((o) => !!o).map((o) => labelOf(o!, words.value)))
const labels = computed(() => all.value.filter((l) => l.tracking))
const skipped = computed(() => all.value.filter((l) => !l.tracking))
/** An order that isn't there has no number to show: the start of its id, as in the address. */
const missing = computed(() => orders.missing.value.map((id) => `\u2066${id.slice(0, 8)}\u2069`))
const masked = computed(() => labels.value.some((l) => isMaskedPhone(l.phone)))
const waiting = computed(() => !ready.value || (allowed.value && orders.pending.value))
const date = computed(() => formatDate(new Date().toISOString(), 'en', 'medium', timeZone.value))
const listed = (list: Label[]) => list.slice(0, 5).map((l) => `#${orderNo(l.number)}`).join(locale.value === 'ar' ? '، ' : ', ') + (list.length > 5 ? '…' : '')

const print = () => window.print()
const downloading = ref(false)
async function download() {
  if (downloading.value) return
  downloading.value = true
  try {
    const file = await call(useApi().POST('/couriers/labels', { params: inWorkspace(), body: { order_ids: labels.value.map((l) => l.id), format: 'pdf' }, parseAs: 'blob' }))
    const url = URL.createObjectURL(file as unknown as Blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `labels-${todayIn(timeZone.value)}.pdf`
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 60_000)
  } catch (e) {
    toast.error(explain(e))
  } finally {
    downloading.value = false
  }
}
</script>

<template>
  <main class="label-page min-h-dvh bg-surface-sunken">
    <header class="flex min-h-topbar flex-wrap items-center gap-x-3 gap-y-2 border-b border-line bg-surface px-gutter py-2 print:hidden">
      <UiButton to="/orders" variant="ghost" size="sm" icon="arrowStart" :label="t('labels.back')" />
      <h1 class="text-title font-semibold">{{ labels.length ? t('labels.count', { n: labels.length }, labels.length) : t('labels.title') }}</h1>
      <p class="text-caption text-muted max-md:order-last max-md:basis-full">{{ t('labels.size') }}</p>
      <div class="ms-auto flex gap-2">
        <UiButton size="sm" variant="secondary" :disabled="!labels.length || waiting" :loading="downloading" @click="download"><UiIcon name="download" :size="14" />{{ t('labels.pdf') }}</UiButton>
        <UiButton size="sm" :disabled="!labels.length || waiting" @click="print"><UiIcon name="print" :size="14" />{{ t('labels.print') }}</UiButton>
      </div>
    </header>

    <div class="space-y-2 px-gutter pt-3 empty:hidden print:hidden">
      <UiAlert v-if="masked" tone="warning">{{ t('labels.masked') }}</UiAlert>
      <UiAlert v-if="skipped.length" tone="info">{{ t('labels.skipped', { orders: listed(skipped) }, skipped.length) }}</UiAlert>
      <UiAlert v-if="missing.length && !waiting" tone="warning" data-missing>{{ t('labels.missing', { n: missing.length, orders: missing.slice(0, 5).join(locale === 'ar' ? '، ' : ', ') + (missing.length > 5 ? '…' : '') }, missing.length) }}</UiAlert>
    </div>

    <div v-if="waiting" class="flex flex-wrap justify-center gap-5 p-5" aria-busy="true" :aria-label="t('labels.loading')"><UiSkeleton v-for="n in Math.min(ids.length || 1, 2)" :key="n" class="h-[150mm] w-[100mm] max-w-full" /></div>
    <UiProblemState v-else-if="!allowed" :kind="view('couriers') === 'on' ? 'permission' : 'feature-off'" centered class="m-gutter" :title="view('couriers') === 'on' ? t('labels.denied') : t('returns.off.title')" :body="view('couriers') === 'on' ? undefined : t('returns.off.body')"><UiButton to="/orders" size="sm" variant="secondary">{{ t('labels.back') }}</UiButton></UiProblemState>
    <UiEmptyState v-else-if="!labels.length" centered class="m-gutter" icon="print" :title="t('labels.empty')" :body="t('labels.emptyBody')"><UiButton to="/orders" size="sm" variant="secondary">{{ t('labels.back') }}</UiButton></UiEmptyState>
    <!-- a label is wider than a small phone: it scrolls inside its own box, never the page -->
    <div v-else class="label-sheet relative flex flex-wrap gap-5 overflow-x-auto p-3 md:justify-center md:p-5">
      <CourierLabel v-for="(l, i) in labels" :key="l.id" :label="l" :index="i + 1" :total="labels.length" :shop="session.workspace?.name ?? ''" :shop-phone="numbers[0]?.display_phone_number ?? null" :governorate="governorates.nameOf(l.governorate)" :date="date" />
    </div>
    <!-- this page has no layout: without its own toaster a failed download would say nothing -->
    <UiToaster class="print:hidden" />
  </main>
</template>

<style>
@page courier-label { size: 100mm 150mm; margin: 0; }
@media print {
  /* the whole document is on the label's page: anything after the labels on another page size would print a blank sheet */
  html:has(.label-page), html:has(.label-page) body { page: courier-label; margin: 0; }
  .label-page { min-height: 0 !important; background: white !important; }
  .label-sheet { display: block !important; overflow: visible !important; padding: 0 !important; }
  .label-sheet > .courier-label { break-after: page; break-inside: avoid; }
  .label-sheet > .courier-label:last-child { break-after: auto; }
}
</style>
