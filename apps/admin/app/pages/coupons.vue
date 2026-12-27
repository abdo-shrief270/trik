<script setup lang="ts">
import type { ActionInput } from '~/components/ActionDialog.vue'

/**
 * Partner and promotion codes (#292), for staff with `platform.billing.manage`: the list, a new code (percent or a
 * fixed amount off the plan price, for one invoice, a number of invoices or every invoice) and stopping one. Creating
 * and stopping need a reason and a fresh code (adminCall asks for it).
 */
const { t, te, locale } = useI18n()
const api = useAdminApi()
const toast = useToast()
useHead({ title: () => `${t('nav.coupons')} · Trik HQ` })

const coupons = ref<BillingCoupon[]>([])
const loading = ref(true)
const failed = ref(false)
async function load(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  if (!quiet) loading.value = true
  try {
    coupons.value = (await adminCall(() => api.GET('/admin/billing/coupons'))).data
    failed.value = false
  } catch {
    if (!quiet) failed.value = true
  } finally {
    loading.value = false
  }
}
useLive('plans', () => load('quiet'))
// the latest uses: who redeemed which code
type Use = { redeemed_at: string; coupon_id: string; code: string | null; workspace_id: string; workspace_name: string | null; applied_by_staff: string | null }
const uses = ref<Use[] | null>(null)
const usesFailed = ref(false)
async function loadUses(how?: unknown) {
  const quiet = how === 'quiet' // a live change: what is on the screen stays there meanwhile
  usesFailed.value = false
  try { uses.value = (await adminCall(() => api.GET('/admin/billing/coupons/uses', { params: { query: { limit: 20 } } }))).data as Use[] } catch { if (!quiet) usesFailed.value = true }
}
useLive('plans', () => loadUses('quiet'))
// the plans a code can be limited to. From the admin API: HQ's host serves nothing else, and its 404 for the public
// catalogue read as "your session is over" and signed staff out of this page
const w = useFeatureWords()
onMounted(() => {
  void load()
  void loadUses()
  void w.loadPlans()
})

const { when, num: n } = useWhen()
const desk = useDesk()
const columns = computed<HqColumn[]>(() => [
  { id: 'code', label: t('billing.coupons.code'), primary: true },
  { id: 'value', label: t('billing.coupons.value') },
  { id: 'duration', label: t('billing.coupons.form.duration') },
  { id: 'plans', label: t('billing.coupons.form.plans') },
  { id: 'uses', label: t('billing.coupons.uses') },
  { id: 'expires_at', label: t('billing.coupons.expires'), class: 'text-muted' },
  { id: 'state', label: t('billing.coupons.stateLabel') },
  { id: 'actions', label: t('states.actions'), hideLabel: true, align: 'end' },
])
const stateTone = { active: 'ok', stopped: 'bad', expired: 'mute', usedUp: 'mute' } as const
const explain = (p: ApiProblem) => { const key = hqBillingErrorKey(p); return key ? t(key) : null }

// stopping one
const dialog = ref<{ title: string; target: string; description: string; danger: boolean; run: (input: ActionInput) => Promise<void> } | null>(null)
function stop(c: BillingCoupon) {
  dialog.value = {
    title: t('billing.coupons.stop'),
    target: c.code,
    description: t('billing.coupons.stopHint', { code: c.code }),
    danger: true,
    run: async ({ reason }) => {
      const res = (await adminCall(() => api.POST('/admin/billing/coupons/{coupon}/deactivate', { params: { path: { coupon: c.id } }, body: { reason } }))).data
      coupons.value = coupons.value.map((x) => (x.id === res.id ? res : x))
      toast.success(t('billing.coupons.stopped', { code: c.code }))
    },
  }
}
const shownPlans = computed(() => w.plans.value.filter((p) => p.key !== 'trial').map((p) => ({ key: p.key, name: w.plan(p.key) })))
const planName = w.plan
const used = computed(() => coupons.value.reduce((s, c) => s + c.used_count, 0))
const duration = (c: BillingCoupon) => (c.duration === 'repeating' ? t('billing.coupons.repeatingN', { n: n(c.duration_months ?? 0) }, c.duration_months ?? 0) : te(`billing.coupons.durations.${c.duration}`) ? t(`billing.coupons.durations.${c.duration}`) : c.duration)
const filters = reactive({ q: '', state: '', plan: '' })
const states = computed(() => (['active', 'stopped', 'expired', 'usedUp'] as const).map((s) => ({ value: s, label: t(`billing.coupons.state.${s}`) })))
const planOptions = computed(() => shownPlans.value.map((p) => ({ value: p.key, label: p.name })))
const shown = computed(() => {
  const q = filters.q.trim().toLocaleLowerCase()
  return coupons.value.filter((c) => (!q || c.code.toLocaleLowerCase().includes(q) || (c.partner ?? '').toLocaleLowerCase().includes(q)) && (!filters.state || couponState(c) === filters.state) && (!filters.plan || !c.plans?.length || c.plans.includes(filters.plan)))
})
const filtered = computed(() => !!(filters.q || filters.state || filters.plan))
const useColumns = computed<HqColumn[]>(() => [
  { id: 'redeemed_at', label: t('audit.when'), class: 'text-muted' },
  { id: 'workspace', label: t('workspaces.name'), primary: true },
  { id: 'code', label: t('billing.coupons.code') },
  { id: 'how', label: t('billing.coupons.how') },
])
const writing = ref(false)
function created(c: BillingCoupon) {
  coupons.value = [c, ...coupons.value]
  writing.value = false
}
</script>

<template>
  <UiFrame :title="t('nav.coupons')">
    <template #topbar><HqSub>{{ t('billing.coupons.sub') }}</HqSub></template>
    <HqFilterBar :label="t('ff.filters')">
      <UiSearchField v-model="filters.q" class="w-full md:w-72" :label="t('billing.coupons.search')" :placeholder="t('billing.coupons.search')" />
      <HqFilter v-model="filters.state" :label="t('billing.coupons.stateLabel')" :options="states" />
      <HqFilter v-if="planOptions.length" v-model="filters.plan" :label="t('billing.plan')" :options="planOptions" />
      <template v-if="coupons.length" #end>{{ t('billing.coupons.countLine', { n: n(coupons.length), active: n(coupons.filter((c) => couponState(c) === 'active').length), used: t('billing.coupons.usedN', { n: n(used) }, used) }, coupons.length) }}</template>
    </HqFilterBar>
    <div class="flex flex-col gap-4 pb-5">
      <div class="min-w-0">
        <HqTable :caption="t('nav.coupons')" :columns="columns" :rows="shown" :stack-below="760" :loading="loading && !coupons.length" :error="failed && !coupons.length" :skeleton-rows="4" class="md:rounded-none md:border-x-0 md:border-t-0">
          <template #phone="{ row }"><HqRow code :title="row.code" :lines="[row.partner, [row.kind === 'fixed' ? hqMoney(row.value, locale, row.currency ?? 'EGP') : couponValue(row, locale), duration(row)], [row.plans?.length ? row.plans.map(planName).join(t('states.listSep')) : t('billing.coupons.allPlans'), `${t('billing.coupons.uses')}: ${row.max_uses ? t('billing.coupons.usesOf', { used: n(row.used_count), max: n(row.max_uses) }) : n(row.used_count)}`], `${t('billing.coupons.expires')}: ${row.expires_at ? when(row.expires_at) : t('billing.coupons.never')}`]"><template #end><UiChip :tone="stateTone[couponState(row)]">{{ t(`billing.coupons.state.${couponState(row)}`) }}</UiChip></template><UiButton v-if="row.active" size="sm" variant="secondary" :aria-label="`${t('billing.coupons.stop')} · ${row.code}`" @click="stop(row)">{{ t('billing.coupons.stopShort') }}</UiButton></HqRow></template>
          <template #cell-code="{ row }"><HqCode :value="row.code" /><span v-if="row.partner" class="block text-caption font-normal text-muted"><bdi>{{ row.partner }}</bdi></span></template>
          <template #cell-value="{ row }"><bdi class="font-medium">{{ row.kind === 'fixed' ? hqMoney(row.value, locale, row.currency ?? 'EGP') : couponValue(row, locale) }}</bdi></template>
          <template #cell-duration="{ row }">{{ duration(row) }}</template>
          <template #cell-plans="{ row }">{{ row.plans?.length ? row.plans.map(planName).join(t('states.listSep')) : t('billing.coupons.allPlans') }}</template>
          <template #cell-uses="{ row }"><bdi>{{ row.max_uses ? t('billing.coupons.usesOf', { used: n(row.used_count), max: n(row.max_uses) }) : n(row.used_count) }}</bdi></template>
          <template #cell-expires_at="{ row }">{{ row.expires_at ? when(row.expires_at) : t('billing.coupons.never') }}</template>
          <template #cell-state="{ row }"><UiChip :tone="stateTone[couponState(row)]">{{ t(`billing.coupons.state.${couponState(row)}`) }}</UiChip></template>
          <template #cell-actions="{ row }"><UiButton v-if="row.active" size="sm" variant="secondary" :aria-label="`${t('billing.coupons.stop')} · ${row.code}`" @click="stop(row)">{{ t('billing.coupons.stopShort') }}</UiButton></template>
          <template #empty>
            <UiEmptyState v-if="filtered" variant="filtered" :title="t('billing.coupons.none')" :body="t('ff.noneBody')"><UiButton variant="secondary" @click="Object.assign(filters, { q: '', state: '', plan: '' })">{{ t('states.empty.clearFilter') }}</UiButton></UiEmptyState>
            <UiEmptyState v-else icon="coin" :title="t('billing.coupons.empty')" :body="t('billing.coupons.emptyBody')" />
          </template>
          <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load" /></template>
        </HqTable>
      </div>
      <div class="px-gutter max-md:px-3">
        <HqCard :title="t('billing.coupons.latest')" flush>
          <div class="min-w-0">
            <HqTable :caption="t('billing.coupons.latest')" :columns="useColumns" :rows="uses ?? []" :row-key="(u) => `${u.coupon_id}-${u.workspace_id}-${u.redeemed_at}`" :loading="!uses && !usesFailed" :error="usesFailed" :skeleton-rows="3" class="md:rounded-none md:border-0">
              <template #phone="{ row }"><HqRow :to="`/workspaces/${row.workspace_id}?tab=billing`" :title="row.workspace_name ?? row.workspace_id" :lines="[[when(row.redeemed_at), row.applied_by_staff ? t('billing.coupons.byStaff', { who: row.applied_by_staff.split('@')[0]! }) : t('billing.coupons.bySeller')]]"><template #end><HqCode v-if="row.code" :value="row.code" /></template></HqRow></template>
              <template #cell-redeemed_at="{ row }">{{ when(row.redeemed_at) }}</template>
              <template #cell-workspace="{ row }"><NuxtLink :to="`/workspaces/${row.workspace_id}?tab=billing`" class="relative font-medium text-indigo hit-44 hover:underline"><bdi>{{ row.workspace_name ?? row.workspace_id }}</bdi></NuxtLink></template>
              <template #cell-code="{ row }"><HqCode v-if="row.code" :value="row.code" /><span v-else>–</span></template>
              <template #cell-how="{ row }">{{ row.applied_by_staff ? t('billing.coupons.byStaff', { who: row.applied_by_staff.split('@')[0] }) : t('billing.coupons.bySeller') }}</template>
              <template #empty><UiEmptyState compact :title="t('billing.coupons.noUses')" /></template>
              <template #error><UiErrorState compact :message="t('states.error.list')" @retry="loadUses" /></template>
            </HqTable>
          </div>
        </HqCard>
      </div>
    </div>
    <UiBottomBar v-if="!desk" :label="t('billing.coupons.new')"><UiButton data-new-code @click="writing = true"><UiIcon name="plus" :size="16" />{{ t('billing.coupons.new') }}</UiButton></UiBottomBar>
    <template v-if="desk" #aside><div class="p-3.5"><HqCard :title="t('billing.coupons.form.title')"><CouponForm :plans="shownPlans" @created="created" /></HqCard></div></template>
    <UiSheet v-model="writing" :title="t('billing.coupons.form.title')"><CouponForm v-if="writing" :plans="shownPlans" @created="created" /></UiSheet>
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" @stale="load()" />
  </UiFrame>
</template>
