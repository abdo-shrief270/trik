<script setup lang="ts">
import type { components } from '~/types/api'
import type { ActionRequest } from '~/components/ActionDialog.vue'

/** Workspace deletions (#427, H10): what is waiting for an owner, what a deletion would remove, what runs when, and what already happened. */
type Deletion = components['schemas']['AdminWorkspaceDeletion']
type Filter = 'open' | 'done' | 'cancelled'
type Impact = { members: number; conversations: number; orders: number; contacts: number; numbers: number; stores: number; invoices: number; open_invoices: number }

const { t } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
const { when, num } = useWhen()
useHead({ title: () => `${t('nav.deletions')} · Trik HQ` })

const filter = ref<Filter>('open')
const { items, next, loading, loadingMore, failed, load, more, refresh } = useCursorList<Deletion>((cursor) =>
  adminCall(() => api.GET('/admin/deletions', { params: { query: { status: filter.value, per_page: 50, ...(cursor ? { cursor } : {}) } } })))
onMounted(() => load())
useLive('deletions', async () => {
  await refresh()
  if (picked.value) picked.value = items.value.find((d) => d.id === picked.value?.id) ?? picked.value
})
watch(filter, () => { items.value = []; next.value = null; picked.value = null; load() })
const dialog = ref<ActionRequest | null>(null)

const picked = ref<Deletion | null>(null)
const panel = ref(false)
const impact = ref<Impact | null>(null)
const impactFailed = ref(false)
const isOpen = (d: Deletion) => ['requested', 'scheduled'].includes(d.status)
async function pick(d: Deletion) {
  picked.value = d
  panel.value = true
  impact.value = null
  impactFailed.value = false
  if (!isOpen(d)) return
  try {
    const res = (await adminCall(() => api.GET('/admin/deletions/{deletion}/impact', { params: { path: { deletion: d.id } } }))).data
    if (picked.value?.id === d.id) impact.value = res
  } catch {
    if (picked.value?.id === d.id) impactFailed.value = true
  }
}
function replace(d: Deletion): void {
  items.value = items.value.map((x) => (x.id === d.id ? d : x)).filter((x) => filter.value !== 'open' || isOpen(x))
  if (picked.value?.id === d.id) picked.value = isOpen(d) || filter.value !== 'open' ? d : null
}
const mayApprove = (d: Deletion) => d.status === 'requested' && session.can('platform.deletions.approve') && !d.yours
function approve(d: Deletion) {
  dialog.value = {
    title: t('deletions.approve'),
    target: d.workspace_name,
    description: t('deletions.approveHint', { name: d.workspace_name }),
    danger: true,
    impact: impact.value ? [{ n: num(impact.value.conversations), label: t('deletions.impact.conversations') }, { n: num(impact.value.orders), label: t('deletions.impact.orders') }, { n: num(impact.value.contacts), label: t('deletions.impact.contacts') }] : undefined,
    fields: { confirmText: d.workspace_name, noReason: true }, // the requester's reason is on record
    run: async () => {
      replace((await adminCall(() => api.POST('/admin/deletions/{deletion}/approve', { params: { path: { deletion: d.id } } }))).data)
      useToast().success(t('states.done.deletionApproved', { name: d.workspace_name }))
    },
  }
}
function cancel(d: Deletion) {
  dialog.value = {
    title: t('deletions.cancel'),
    target: d.workspace_name,
    description: t('deletions.cancelHint', { name: d.workspace_name }),
    run: async ({ reason }) => {
      replace((await adminCall(() => api.POST('/admin/deletions/{deletion}/cancel', { params: { path: { deletion: d.id } }, body: { reason } }))).data)
      useToast().success(t('states.done.deletionCancelled', { name: d.workspace_name }))
    },
  }
}
const tone = (s: Deletion['status']) => (s === 'scheduled' ? 'bad' : s === 'requested' ? 'warn' : 'mute')
const tabs = computed(() => (['open', 'done', 'cancelled'] as const).map((f) => ({ id: f, label: t(`deletions.filter.${f}`) })))
const columns = computed<HqColumn[]>(() => [
  { id: 'workspace', label: t('workspaces.name'), primary: true },
  { id: 'asked', label: t('deletions.requested') },
  { id: 'reason', label: t('actions.reason') },
  { id: 'state', label: t('workspaces.state') },
  { id: 'runs', label: t(filter.value === 'cancelled' ? 'deletions.cancelled' : filter.value === 'done' ? 'deletions.done' : 'deletions.runs') },
])
const IMPACT = ['conversations', 'orders', 'contacts', 'members', 'numbers', 'stores'] as const
</script>

<template>
  <UiFrame v-model:aside-open="panel" :title="t('nav.deletions')" :aside-label="t('deletions.one')">
    <template #topbar><HqSub>{{ t('deletions.sub') }}</HqSub></template>
    <div class="shrink-0 px-gutter pt-1"><UiTabs id="deletions" :model-value="filter" :label="t('states.deletions.tabsLabel')" :tabs="tabs" @update:model-value="(v) => (filter = v as Filter)" /></div>
    <div :id="tabPanelId('deletions', filter)" role="tabpanel" :aria-labelledby="tabDomId('deletions', filter)" class="min-w-0">
      <HqTable
        :caption="t(`deletions.filter.${filter}`)" :columns="columns" :rows="items" :stack-below="680" clickable :current="picked?.id" class="md:rounded-none md:border-x-0 md:border-t-0"
        :loading="loading" :error="failed" :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="more" @row-click="pick"
      >
        <template #phone="{ row }"><HqRow press :title="row.workspace_name" :lines="[row.reason, [row.requested_by.split('@')[0], when(row.requested_at)], `${t('deletions.runs')}: ${row.status === 'requested' ? t('deletions.after') : when(row.cancelled_at ?? row.done_at ?? row.run_after)}`]" @press="pick(row)"><template #lead><UiAvatar :id="row.workspace_id" :name="row.workspace_name" square size="sm" /></template><template #end><UiChip :tone="tone(row.status)">{{ t(`deletions.status.${row.status}`) }}</UiChip></template></HqRow></template>
        <template #cell-workspace="{ row }"><button type="button" class="inline-flex items-center gap-2.5 text-start" @click="pick(row)"><UiAvatar :id="row.workspace_id" :name="row.workspace_name" square size="sm" /><bdi class="font-semibold text-indigo">{{ row.workspace_name }}</bdi></button></template>
        <template #cell-asked="{ row }"><HqPerson :name="row.requested_by" /><span class="block text-caption text-muted">{{ when(row.requested_at) }}</span></template>
        <template #cell-reason="{ row }"><span class="break-words"><bdi>{{ row.reason }}</bdi></span></template>
        <template #cell-state="{ row }"><UiChip :tone="tone(row.status)">{{ t(`deletions.status.${row.status}`) }}</UiChip><span v-if="row.approved_by && row.status === 'scheduled'" class="block text-caption text-muted">{{ t('deletions.approvedBy', { by: row.approved_by.split('@')[0] }) }}</span></template>
        <template #cell-runs="{ row }"><span :class="row.status === 'scheduled' ? 'font-semibold text-danger' : 'text-muted'">{{ row.status === 'requested' ? t('deletions.after') : when(row.cancelled_at ?? row.done_at ?? row.run_after) }}</span></template>
        <template #empty>
          <UiEmptyState v-if="filter === 'open'" variant="done" :title="t('states.empty.deletions.openTitle')" :body="t('states.empty.deletions.openBody')" />
          <UiEmptyState v-else icon="trash" :title="t(`states.empty.deletions.${filter}Title`)" :body="t(`states.empty.deletions.${filter}Body`)" />
        </template>
        <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
      </HqTable>
      <p class="px-gutter py-3 text-caption text-muted">{{ t('deletions.how') }}</p>
    </div>

    <template v-if="picked" #aside>
      <UiEndPanel :title="picked.workspace_name" :subtitle="t('deletions.by', { by: picked.requested_by.split('@')[0] })" @close="picked = null">
        <template #avatar><UiAvatar :id="picked.workspace_id" :name="picked.workspace_name" square /></template>
        <UiEndPanelSection v-if="isOpen(picked)" :title="t('deletions.what')">
          <UiErrorState v-if="impactFailed" compact :message="t('deletions.impactFailed')" @retry="pick(picked)" />
          <UiSkeletonRows v-else-if="!impact" shape="lines" :rows="5" />
          <template v-else>
            <HqFacts><HqFact v-for="k in IMPACT" :key="k" :label="t(`deletions.impact.${k}`)" :value="num(impact[k])" /></HqFacts>
            <p class="mt-2 text-caption text-muted">{{ t('deletions.invoicesKept', { n: num(impact.invoices) }) }}</p>
          </template>
        </UiEndPanelSection>
        <UiEndPanelSection v-if="picked.status === 'requested'" :title="t('deletions.before')">
          <ul class="flex flex-col gap-2">
            <li v-if="impact" class="flex items-start gap-2" :class="impact.open_invoices ? 'text-warning' : ''"><UiIcon :name="impact.open_invoices ? 'alert' : 'check'" :size="14" class="mt-1 shrink-0" />{{ impact.open_invoices ? t('deletions.openInvoices', { n: num(impact.open_invoices) }) : t('deletions.noOpenInvoices') }}</li>
            <li class="flex items-start gap-2"><UiIcon name="info" :size="14" class="mt-1 shrink-0" /><span>{{ t('actions.reason') }}: <span dir="auto">“{{ picked.reason }}”</span></span></li>
            <li v-if="picked.yours" class="flex items-start gap-2 text-warning"><UiIcon name="alert" :size="14" class="mt-1 shrink-0" />{{ t('deletions.needsAnother') }}</li>
          </ul>
        </UiEndPanelSection>
        <UiEndPanelSection :title="t(isOpen(picked) ? 'deletions.happens' : 'deletions.happened')">
          <ul v-if="isOpen(picked)" class="flex flex-col gap-2.5">
            <li class="flex gap-2.5"><span class="mt-1.5 size-2 shrink-0 rounded-pill bg-risk-medium" aria-hidden="true" /><span>{{ picked.approved_at ? t('deletions.approvedAt', { by: picked.approved_by?.split('@')[0] ?? '–', when: when(picked.approved_at) }) : t('deletions.approveStep') }}<span class="block text-caption text-muted">{{ t('deletions.approveStepHint') }}</span></span></li>
            <li class="flex gap-2.5"><span class="mt-1.5 size-2 shrink-0 rounded-pill bg-danger" aria-hidden="true" /><span>{{ picked.run_after ? when(picked.run_after) : t('deletions.later') }}<span class="block text-caption text-muted">{{ t('deletions.laterHint') }}</span></span></li>
          </ul>
          <HqFacts v-else>
            <HqFact v-if="picked.approved_at" :label="t('deletions.approved')"><HqPerson :name="picked.approved_by" plain /> · {{ when(picked.approved_at) }}</HqFact>
            <HqFact v-if="picked.cancelled_at" :label="t('deletions.cancelled')"><HqPerson :name="picked.cancelled_by" plain /> · {{ when(picked.cancelled_at) }}</HqFact>
            <HqFact v-if="picked.cancel_reason" :label="t('actions.reason')"><span dir="auto">“{{ picked.cancel_reason }}”</span></HqFact>
            <HqFact v-if="picked.done_at" :label="t('deletions.done')" :value="when(picked.done_at)" />
          </HqFacts>
        </UiEndPanelSection>
        <div v-if="isOpen(picked)" class="flex flex-col gap-2">
          <UiButton v-if="mayApprove(picked)" variant="danger" block :disabled="!impact" @click="approve(picked)">{{ t('deletions.approve') }}</UiButton>
          <UiButton variant="secondary" block @click="cancel(picked)">{{ t(picked.status === 'requested' ? 'deletions.cancelRequest' : 'deletions.cancel') }}</UiButton>
          <UiButton v-if="session.can('platform.workspaces.view')" variant="ghost" block :to="`/workspaces/${picked.workspace_id}`">{{ t('workspaces.open') }}</UiButton>
        </div>
      </UiEndPanel>
    </template>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" @stale="load()" />
  </UiFrame>
</template>
