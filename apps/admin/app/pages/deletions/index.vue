<script setup lang="ts">
import type { components } from '~/types/api'

/** Workspace deletions (#427): what is waiting for an owner, what runs when, and what already happened. */
type Deletion = components['schemas']['AdminWorkspaceDeletion']
type Filter = 'open' | 'done' | 'cancelled'

const { t, locale } = useI18n()
const session = useAdminSession()
const api = useAdminApi()
useHead({ title: () => `${t('nav.deletions')} · Trik admin` })

const filter = ref<Filter>('open')
const items = ref<Deletion[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const loadingMore = ref(false)
const failed = ref(false)
type Dialog = { title: string; description: string; danger?: boolean; fields?: { confirmText?: string; noReason?: boolean }; run: (input: { reason: string }) => Promise<void> }
const dialog = ref<Dialog | null>(null)

let run = 0
async function load(cursor?: string) {
  const mine = ++run
  if (cursor) loadingMore.value = true
  else loading.value = true
  failed.value = false
  try {
    const res = await adminCall(() => api.GET('/admin/deletions', { params: { query: { status: filter.value, per_page: 50, ...(cursor ? { cursor } : {}) } } }))
    if (mine !== run) return // another tab was opened meanwhile
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    if (mine !== run) return
    if (cursor) useToast().error(t('states.error.more'))
    else {
      items.value = []
      next.value = null
      failed.value = true
    }
  } finally {
    if (mine === run) {
      loading.value = false
      loadingMore.value = false
    }
  }
}
onMounted(() => load())
watch(filter, () => {
  items.value = []
  next.value = null
  load()
})

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
function replace(d: Deletion): void {
  items.value = items.value.map((x) => (x.id === d.id ? d : x)).filter((x) => filter.value !== 'open' || ['requested', 'scheduled'].includes(x.status))
}

function approve(d: Deletion) {
  dialog.value = {
    title: t('deletions.approve'),
    description: t('deletions.approveHint', { name: d.workspace_name }),
    danger: true,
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
    description: t('deletions.cancelHint', { name: d.workspace_name }),
    run: async ({ reason }) => {
      replace((await adminCall(() => api.POST('/admin/deletions/{deletion}/cancel', { params: { path: { deletion: d.id } }, body: { reason } }))).data)
      useToast().success(t('states.done.deletionCancelled', { name: d.workspace_name }))
    },
  }
}
const tone = (s: Deletion['status']) => (s === 'scheduled' ? 'danger' : s === 'requested' ? 'warning' : 'neutral')
const tabs = computed(() => (['open', 'done', 'cancelled'] as const).map((f) => ({ id: f, label: t(`deletions.filter.${f}`) })))
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('nav.deletions')" :subtitle="t('deletions.sub')" />

    <UiTabs id="deletions" :model-value="filter" :label="t('states.deletions.tabsLabel')" :tabs="tabs" class="mb-4" @update:model-value="(v) => (filter = v as Filter)" />
    <div :id="tabPanelId('deletions', filter)" role="tabpanel" :aria-labelledby="tabDomId('deletions', filter)">
      <UiCard v-if="failed"><UiErrorState compact :message="t('states.error.list')" :retrying="loading" @retry="load()" /></UiCard>
      <ul v-else-if="loading && !items.length" class="flex flex-col gap-3" aria-busy="true" data-test="deletions-skeleton">
        <li class="sr-only">{{ t('ui.loading') }}</li>
        <li v-for="i in 3" :key="i" class="rounded-card border border-line bg-surface p-5">
          <UiSkeleton class="h-5 w-48 max-w-full" /><UiSkeleton class="mt-3 h-4 w-full" /><UiSkeleton class="mt-2 h-4 w-2/3" />
        </li>
      </ul>
      <UiCard v-else-if="!items.length">
        <UiEmptyState v-if="filter === 'open'" variant="done" :title="t('states.empty.deletions.openTitle')" :body="t('states.empty.deletions.openBody')" />
        <UiEmptyState v-else icon="trash" :title="t(`states.empty.deletions.${filter}Title`)" :body="t(`states.empty.deletions.${filter}Body`)" />
      </UiCard>
      <template v-else>
        <ul class="flex flex-col gap-3">
          <li v-for="d in items" :key="d.id" class="rounded-card border border-line bg-surface p-5">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
              <h2 class="min-w-0 text-title font-bold break-words">
                <NuxtLink v-if="d.status !== 'done'" :to="`/workspaces/${d.workspace_id}`" class="text-indigo hover:underline">{{ d.workspace_name }}</NuxtLink>
                <template v-else>{{ d.workspace_name }}</template>
              </h2>
              <UiBadge :tone="tone(d.status)">{{ t(`deletions.status.${d.status}`) }}</UiBadge>
              <span class="flex flex-wrap gap-2 sm:ms-auto">
                <UiButton v-if="d.status === 'requested' && session.can('platform.deletions.approve') && !d.yours" size="sm" variant="danger" @click="approve(d)">{{ t('deletions.approve') }}</UiButton>
                <UiButton v-if="['requested', 'scheduled'].includes(d.status)" size="sm" variant="secondary" @click="cancel(d)">{{ t('deletions.cancel') }}</UiButton>
              </span>
            </div>
            <p class="mt-2 text-body break-words" dir="auto">“{{ d.reason }}”</p>
            <dl class="mt-3 grid gap-x-6 gap-y-1 text-sm text-muted sm:grid-cols-2">
              <div><dt class="inline">{{ t('deletions.requested') }}</dt> <dd class="inline" dir="auto">{{ d.requested_by }} · {{ ago(d.requested_at) }}</dd></div>
              <div v-if="d.approved_at"><dt class="inline">{{ t('deletions.approved') }}</dt> <dd class="inline" dir="auto">{{ d.approved_by }} · {{ ago(d.approved_at) }}</dd></div>
              <div v-if="d.status === 'scheduled'" class="font-semibold text-danger"><dt class="inline">{{ t('deletions.runs') }}</dt> <dd class="inline">{{ ago(d.run_after) }}</dd></div>
              <div v-if="d.status === 'requested' && d.yours" class="text-warning">{{ t('deletions.needsAnother') }}</div>
              <div v-if="d.cancelled_at"><dt class="inline">{{ t('deletions.cancelled') }}</dt> <dd class="inline" dir="auto">{{ d.cancelled_by }} · {{ ago(d.cancelled_at) }} · “{{ d.cancel_reason }}”</dd></div>
              <div v-if="d.done_at"><dt class="inline">{{ t('deletions.done') }}</dt> <dd class="inline">{{ ago(d.done_at) }}</dd></div>
            </dl>
          </li>
        </ul>
        <UiPagination class="mt-4" :loaded="items.length" :has-more="!!next" :loading="loadingMore" @load-more="next && load(next)" />
      </template>
    </div>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </UiPage>
</template>
