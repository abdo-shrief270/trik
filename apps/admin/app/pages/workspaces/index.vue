<script setup lang="ts">
import type { components } from '~/types/api'

type Row = components['schemas']['AdminWorkspaceRow']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.workspaces')} · Trik admin` })

const q = ref('')
const includeLab = ref(false)
const items = ref<Row[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)

async function load(cursor?: string) {
  loading.value = true
  failed.value = false
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/workspaces', {
      params: { query: { per_page: 50, ...(q.value.trim() ? { q: q.value.trim() } : {}), ...(includeLab.value ? { include_lab: true } : {}), ...(cursor ? { cursor } : {}) } },
    }))
    items.value = cursor ? [...items.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(() => load())
watch(includeLab, () => load())

const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.workspaces') }}</h1>
    <p class="mt-2 text-muted">{{ t('workspaces.sub') }}</p>

    <form class="mt-6 flex flex-wrap items-end gap-3" role="search" @submit.prevent="load()">
      <div class="w-96"><UiInput v-model="q" :label="t('workspaces.search')" :hint="t('workspaces.searchHint')" /></div>
      <UiButton type="submit" variant="secondary" :loading="loading">{{ t('workspaces.find') }}</UiButton>
      <label class="flex items-center gap-2 text-sm"><input v-model="includeLab" type="checkbox"> {{ t('workspaces.includeLab') }}</label>
    </form>

    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <div class="mt-6 overflow-x-auto rounded-2xl border border-line bg-white">
      <table class="w-full text-start text-sm">
        <thead class="border-b border-line text-muted">
          <tr>
            <th class="px-4 py-3 text-start font-semibold">{{ t('workspaces.name') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('workspaces.owner') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('workspaces.connected') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('workspaces.orders30') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('workspaces.lastActivity') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-line">
          <tr v-for="w in items" :key="w.id" class="hover:bg-paper">
            <td class="px-4 py-3">
              <NuxtLink :to="`/workspaces/${w.id}`" class="font-medium text-indigo-strong hover:underline">{{ w.name }}</NuxtLink>
              <UiBadge v-if="w.lab" class="ms-2" tone="warning">LAB</UiBadge>
              <UiBadge v-if="w.suspended" class="ms-2" tone="danger">{{ t('actions.suspended') }}</UiBadge>
              <div class="text-xs text-muted">{{ w.organization?.name }} · {{ t('workspaces.members', { n: w.members }) }}</div>
            </td>
            <td class="px-4 py-3"><span dir="ltr">{{ w.owner_email ?? '–' }}</span></td>
            <td class="px-4 py-3">{{ t('workspaces.numbersStores', { n: w.numbers_active, s: w.stores_active }) }}</td>
            <td class="px-4 py-3">{{ w.orders_30d }}</td>
            <td class="px-4 py-3 text-muted">{{ ago(w.last_message_at ?? w.last_order_at) }}</td>
          </tr>
          <tr v-if="!items.length && !loading"><td colspan="5" class="px-4 py-8 text-center text-muted">{{ t('workspaces.none') }}</td></tr>
        </tbody>
      </table>
    </div>
    <div v-if="next" class="mt-4 flex justify-center"><UiButton variant="secondary" :loading="loading" @click="load(next)">{{ t('audit.more') }}</UiButton></div>
  </div>
</template>
