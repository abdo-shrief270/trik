<script setup lang="ts">
import type { components } from '~/types/api'

type Event = components['schemas']['AdminAuditEvent']

const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.audit')} · Trik admin` })

const action = ref('')
const items = ref<Event[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)

async function load(cursor?: string) {
  loading.value = true
  failed.value = false
  try {
    const res = await adminCall(() => useAdminApi().GET('/admin/audit', {
      params: { query: { per_page: 50, ...(action.value.trim() ? { action: action.value.trim() } : {}), ...(cursor ? { cursor } : {}) } },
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

const fmt = (iso: string) => new Intl.DateTimeFormat(locale.value === 'ar' ? 'ar-EG' : 'en-GB', { dateStyle: 'medium', timeStyle: 'medium' }).format(new Date(iso))
</script>

<template>
  <div class="mx-auto max-w-6xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.audit') }}</h1>
    <p class="mt-2 text-muted">{{ t('audit.sub') }}</p>

    <form class="mt-6 flex items-end gap-3" @submit.prevent="load()">
      <div class="w-72"><UiInput v-model="action" :label="t('audit.action')" :hint="t('audit.actionHint')" dir="ltr" /></div>
      <UiButton type="submit" variant="secondary" :loading="loading">{{ t('audit.filter') }}</UiButton>
    </form>

    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <div class="mt-6 overflow-x-auto rounded-2xl border border-line bg-white">
      <table class="w-full text-start text-sm">
        <thead class="border-b border-line text-muted">
          <tr>
            <th class="px-4 py-3 text-start font-semibold">{{ t('audit.when') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('audit.who') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('audit.what') }}</th>
            <th class="px-4 py-3 text-start font-semibold">{{ t('audit.where') }}</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-line">
          <tr v-for="e in items" :key="e.id">
            <td class="px-4 py-3 whitespace-nowrap text-muted">{{ fmt(e.at) }}</td>
            <td class="px-4 py-3"><span dir="ltr">{{ e.actor }}</span></td>
            <td class="px-4 py-3 font-mono text-[13px]"><span dir="ltr">{{ auditSummary(e) }}</span></td>
            <td class="px-4 py-3 font-mono text-[13px] text-muted"><span dir="ltr">{{ (e.request as Record<string, unknown>)?.ip ?? '' }}</span></td>
          </tr>
          <tr v-if="!items.length && !loading">
            <td colspan="4" class="px-4 py-8 text-center text-muted">{{ t('audit.none') }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-if="next" class="mt-4 flex justify-center">
      <UiButton variant="secondary" :loading="loading" @click="load(next)">{{ t('audit.more') }}</UiButton>
    </div>
  </div>
</template>
