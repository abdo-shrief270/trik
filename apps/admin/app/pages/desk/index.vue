<script setup lang="ts">
import type { components } from '~/types/api'

/** The help desk queue (D1): mine, unassigned, open, all. Newest activity first; refreshes every 30 seconds. */
type Row = components['schemas']['DeskTicket']
type View = 'mine' | 'unassigned' | 'open' | 'all'

const { t, locale } = useI18n()
const api = useAdminApi()
useHead({ title: () => `${t('nav.desk')} · Trik admin` })

const view = ref<View>('unassigned')
const q = ref('')
const items = ref<Row[]>([])
const counts = ref({ mine: 0, unassigned: 0, open: 0 })
const next = ref<string | null>(null)
const failed = ref(false)
const loading = ref(false)

async function load(cursor?: string) {
  loading.value = true
  try {
    const res = await adminCall(() => api.GET('/admin/desk/tickets', { params: { query: { view: view.value, per_page: 50, ...(q.value.trim() ? { q: q.value.trim() } : {}), ...(cursor ? { cursor } : {}) } } }))
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta.next_cursor ?? null
    counts.value = res.meta.counts
    failed.value = false
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(() => load())
watch(view, () => load())
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && load(), 30_000)))
onBeforeUnmount(() => clearInterval(timer))

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const priorityTone = { urgent: 'danger', high: 'warning', normal: 'neutral', low: 'neutral' } as const
const views = computed(() => ([
  { key: 'mine', n: counts.value.mine }, { key: 'unassigned', n: counts.value.unassigned }, { key: 'open', n: counts.value.open }, { key: 'all', n: null },
] as const))
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.desk') }}</h1>
    <p class="mt-2 text-muted">{{ t('desk.sub') }}</p>

    <div class="mt-6 flex flex-wrap items-end gap-3">
      <div class="flex gap-1" role="tablist">
        <UiButton v-for="v in views" :key="v.key" size="sm" role="tab" :aria-selected="view === v.key" :variant="view === v.key ? 'primary' : 'ghost'" @click="view = v.key">
          {{ t(`desk.views.${v.key}`) }}<span v-if="v.n !== null" class="ms-1 opacity-70">{{ v.n }}</span>
        </UiButton>
      </div>
      <form class="ms-auto flex items-end gap-2" role="search" @submit.prevent="load()">
        <div class="w-72"><UiInput v-model="q" :label="t('desk.search')" /></div>
        <UiButton type="submit" variant="secondary" :loading="loading">{{ t('workspaces.find') }}</UiButton>
      </form>
    </div>

    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <div class="mt-4 overflow-x-auto rounded-2xl border border-line bg-white">
      <table class="w-full text-start text-sm">
        <thead class="border-b border-line text-muted">
          <tr>
            <th class="px-4 py-3 text-start font-semibold">{{ t('desk.seller') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('desk.subject') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('desk.priority') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('desk.status') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('desk.assignee') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('desk.updated') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-line">
          <tr v-for="r in items" :key="r.id" class="hover:bg-paper">
            <td class="px-4 py-3"><span class="font-medium">{{ r.workspace_name ?? r.requester.name }}</span><div class="text-xs text-muted" dir="ltr">{{ r.requester.email }} · {{ t(`desk.channels.${r.channel}`) }}</div></td>
            <td class="px-4 py-3"><NuxtLink :to="`/desk/${r.id}`" class="font-medium text-indigo-strong hover:underline" dir="auto">#{{ r.number }} · {{ r.subject }}</NuxtLink></td>
            <td class="px-4 py-3"><UiBadge :tone="priorityTone[r.priority]">{{ t(`desk.priorities.${r.priority}`) }}</UiBadge></td>
            <td class="px-4 py-3">{{ t(`desk.statuses.${r.status}`) }}</td>
            <td class="px-4 py-3 text-muted">{{ r.assignee?.name ?? '–' }}</td>
            <td class="px-4 py-3 text-muted">{{ ago(r.updated_at) }}</td>
          </tr>
          <tr v-if="!items.length && !loading"><td colspan="6" class="px-4 py-8 text-center text-muted">{{ t('desk.none') }}</td></tr>
        </tbody>
      </table>
    </div>
    <div v-if="next" class="mt-4 flex justify-center"><UiButton variant="secondary" :loading="loading" @click="load(next)">{{ t('audit.more') }}</UiButton></div>
  </div>
</template>
