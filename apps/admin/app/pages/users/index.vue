<script setup lang="ts">
import type { components } from '~/types/api'

type Row = components['schemas']['AdminUserRow']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.users')} · Trik admin` })

const q = ref('')
const items = ref<Row[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)

async function load(cursor?: string) {
  loading.value = true
  failed.value = false
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/users', {
      params: { query: { per_page: 50, ...(q.value.trim() ? { q: q.value.trim() } : {}), ...(cursor ? { cursor } : {}) } },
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
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.users') }}</h1>
    <p class="mt-2 text-muted">{{ t('users.sub') }}</p>
    <form class="mt-6 flex items-end gap-3" role="search" @submit.prevent="load()">
      <div class="w-96"><UiInput v-model="q" :label="t('users.search')" :hint="t('users.searchHint')" /></div>
      <UiButton type="submit" variant="secondary" :loading="loading">{{ t('workspaces.find') }}</UiButton>
    </form>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <div class="mt-6 overflow-x-auto rounded-2xl border border-line bg-white">
      <table class="w-full text-start text-sm">
        <thead class="border-b border-line text-muted">
          <tr>
            <th class="px-4 py-3 text-start font-semibold">{{ t('users.name') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('users.email') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('users.security') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('nav.workspaces') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('users.joined') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-line">
          <tr v-for="u in items" :key="u.id" class="hover:bg-paper">
            <td class="px-4 py-3"><NuxtLink :to="`/users/${u.id}`" class="font-medium text-indigo-strong hover:underline">{{ u.name }}</NuxtLink> <UiBadge v-if="u.suspended" tone="danger">{{ t('actions.suspended') }}</UiBadge></td>
            <td class="px-4 py-3"><span dir="ltr">{{ u.email }}</span></td>
            <td class="px-4 py-3">
              <UiBadge :tone="u.email_verified ? 'success' : 'warning'">{{ u.email_verified ? t('users.verified') : t('users.unverified') }}</UiBadge>
              <UiBadge class="ms-1" :tone="u.two_factor ? 'success' : 'neutral'">{{ u.two_factor ? '2FA' : t('users.no2fa') }}</UiBadge>
            </td>
            <td class="px-4 py-3">{{ u.workspaces }}</td>
            <td class="px-4 py-3 text-muted">{{ relativeTime(u.created_at, locale) }}</td>
          </tr>
          <tr v-if="!items.length && !loading"><td colspan="5" class="px-4 py-8 text-center text-muted">{{ t('users.none') }}</td></tr>
        </tbody>
      </table>
    </div>
    <div v-if="next" class="mt-4 flex justify-center"><UiButton variant="secondary" :loading="loading" @click="load(next)">{{ t('audit.more') }}</UiButton></div>
  </div>
</template>
