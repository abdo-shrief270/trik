<script setup lang="ts">
import type { components } from '~/types/api'

/** S20, every action the agent took (#259, #261), and every pause or resume by a person: newest first. */
const open = defineModel<boolean>({ required: true })
const { t, te } = useI18n()
const when = useWhen()
const list = ref<components['schemas']['AiAction'][]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
async function load(more = false) {
  loading.value = true
  failed.value = false
  try {
    const res = await call(useApi().GET('/ai/actions', { params: { ...inWorkspace(), query: { per_page: 30, ...(more && next.value ? { cursor: next.value } : {}) } } }))
    list.value = more ? [...list.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    failed.value = !more
  } finally {
    loading.value = false
  }
}
watch(open, (v) => { if (v) { list.value = []; void load() } })
useLive('ai', async () => {
  if (loading.value) return
  const res = await call(useApi().GET('/ai/actions', { params: { ...inWorkspace(), query: { per_page: 30 } } }))
  if (list.value.length <= res.data.length) next.value = res.meta?.next_cursor ?? null
  list.value = firstPageOver(list.value, res.data, !!res.meta?.next_cursor)
}, { gap: 5_000, when: () => open.value })
const name = (action = '') => { const key = `ai.actionsLog.names.${action.replace(/\./g, '_')}`; return te(key) ? t(key) : action.replace(/[_.]/g, ' ') }
const TONE = { ok: 'ok', refused: 'warn', error: 'bad' } as const
</script>

<template>
  <UiModal v-model="open" :title="t('ai.actionsLog.title')" side>
    <UiSkeletonRows v-if="loading && !list.length" :rows="6" />
    <UiErrorState v-else-if="failed" compact :message="t('errors.generic')" @retry="load()" />
    <UiEmptyState v-else-if="!list.length" compact :title="t('ai.actionsLog.empty')" />
    <ul v-else class="divide-y divide-line-soft">
      <li v-for="a in list" :key="a.id" class="flex items-start justify-between gap-3 py-2.5">
        <div class="min-w-0"><p class="font-medium">{{ name(a.action) }}</p><p class="text-caption text-muted">{{ t(`ai.actionsLog.by.${a.actor ?? 'agent'}`) }} · {{ when(a.created_at, true) }}<template v-if="a.conversation_id"> · <NuxtLink :to="`/inbox?c=${a.conversation_id}`" class="text-indigo hover:underline">{{ t('ai.review.chat') }}</NuxtLink></template></p></div>
        <UiChip :tone="TONE[a.status ?? 'ok']">{{ t(`ai.actionsLog.status.${a.status ?? 'ok'}`) }}</UiChip>
      </li>
    </ul>
    <UiPagination v-if="list.length" class="mt-3" :loaded="list.length" :has-more="!!next" :loading="loading" @load-more="load(true)" />
  </UiModal>
</template>
