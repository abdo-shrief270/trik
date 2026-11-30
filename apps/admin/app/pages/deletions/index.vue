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
const failed = ref(false)
type Dialog = { title: string; description: string; danger?: boolean; fields?: { confirmText?: string; noReason?: boolean }; run: (input: { reason: string }) => Promise<void> }
const dialog = ref<Dialog | null>(null)

async function load(cursor?: string) {
  loading.value = true
  failed.value = false
  try {
    const res = await adminCall(() => api.GET('/admin/deletions', { params: { query: { status: filter.value, per_page: 50, ...(cursor ? { cursor } : {}) } } }))
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(() => load())
watch(filter, () => load())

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
    run: async () => replace((await adminCall(() => api.POST('/admin/deletions/{deletion}/approve', { params: { path: { deletion: d.id } } }))).data),
  }
}
function cancel(d: Deletion) {
  dialog.value = {
    title: t('deletions.cancel'),
    description: t('deletions.cancelHint', { name: d.workspace_name }),
    run: async ({ reason }) => replace((await adminCall(() => api.POST('/admin/deletions/{deletion}/cancel', { params: { path: { deletion: d.id } }, body: { reason } }))).data),
  }
}
const tone = (s: Deletion['status']) => (s === 'scheduled' ? 'danger' : s === 'requested' ? 'warning' : 'neutral')
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.deletions') }}</h1>
    <p class="mt-2 text-muted">{{ t('deletions.sub') }}</p>

    <div class="mt-6 flex gap-2" role="tablist">
      <UiButton v-for="f in (['open', 'done', 'cancelled'] as const)" :key="f" size="sm" role="tab" :aria-selected="filter === f" :variant="filter === f ? 'primary' : 'ghost'" @click="filter = f">{{ t(`deletions.filter.${f}`) }}</UiButton>
    </div>

    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <ul class="mt-6 flex flex-col gap-3">
      <li v-for="d in items" :key="d.id" class="rounded-2xl border border-line bg-white p-5">
        <div class="flex flex-wrap items-center gap-3">
          <NuxtLink v-if="d.status !== 'done'" :to="`/workspaces/${d.workspace_id}`" class="font-display text-lg font-bold text-indigo-strong hover:underline">{{ d.workspace_name }}</NuxtLink>
          <span v-else class="font-display text-lg font-bold">{{ d.workspace_name }}</span>
          <UiBadge :tone="tone(d.status)">{{ t(`deletions.status.${d.status}`) }}</UiBadge>
          <span class="ms-auto flex gap-2">
            <UiButton v-if="d.status === 'requested' && session.can('platform.deletions.approve') && !d.yours" size="sm" variant="danger" @click="approve(d)">{{ t('deletions.approve') }}</UiButton>
            <UiButton v-if="['requested', 'scheduled'].includes(d.status)" size="sm" variant="secondary" @click="cancel(d)">{{ t('deletions.cancel') }}</UiButton>
          </span>
        </div>
        <p class="mt-2 text-[15px]">“{{ d.reason }}”</p>
        <dl class="mt-3 grid gap-x-6 gap-y-1 text-sm text-muted sm:grid-cols-2">
          <div><dt class="inline">{{ t('deletions.requested') }}</dt> <dd class="inline" dir="auto">{{ d.requested_by }} · {{ ago(d.requested_at) }}</dd></div>
          <div v-if="d.approved_at"><dt class="inline">{{ t('deletions.approved') }}</dt> <dd class="inline" dir="auto">{{ d.approved_by }} · {{ ago(d.approved_at) }}</dd></div>
          <div v-if="d.status === 'scheduled'" class="font-semibold text-danger"><dt class="inline">{{ t('deletions.runs') }}</dt> <dd class="inline">{{ ago(d.run_after) }}</dd></div>
          <div v-if="d.status === 'requested' && d.yours" class="text-warning">{{ t('deletions.needsAnother') }}</div>
          <div v-if="d.cancelled_at"><dt class="inline">{{ t('deletions.cancelled') }}</dt> <dd class="inline" dir="auto">{{ d.cancelled_by }} · {{ ago(d.cancelled_at) }} · “{{ d.cancel_reason }}”</dd></div>
          <div v-if="d.done_at"><dt class="inline">{{ t('deletions.done') }}</dt> <dd class="inline">{{ ago(d.done_at) }}</dd></div>
        </dl>
      </li>
      <li v-if="!items.length && !loading" class="rounded-2xl border border-line bg-white px-4 py-8 text-center text-muted">{{ t('deletions.none') }}</li>
    </ul>
    <div v-if="next" class="mt-4 flex justify-center"><UiButton variant="secondary" :loading="loading" @click="load(next)">{{ t('audit.more') }}</UiButton></div>
    <ActionDialog v-if="dialog" v-bind="dialog" @close="dialog = null" @done="dialog = null" />
  </div>
</template>
