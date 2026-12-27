<script setup lang="ts">
import type { components } from '~/types/api'

/** S20, the review queue (#264): the agent's replies nobody checked yet, one after the other: approve, correct or reject. */
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ learned: [] }>()
type Answer = components['schemas']['AiAnswer']
const { t } = useI18n()
const { can } = usePermissions()
const list = ref<Answer[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
async function load(more = false) {
  loading.value = true
  failed.value = false
  try {
    const res = await call(useApi().GET('/ai/answers', { params: { ...inWorkspace(), query: { outcome: 'replied', review_status: 'pending', per_page: 20, ...(more && next.value ? { cursor: next.value } : {}) } } }))
    list.value = more ? [...list.value, ...res.data] : res.data
    next.value = res.meta?.next_cursor ?? null
  } catch {
    failed.value = !more
  } finally {
    loading.value = false
  }
}
watch(open, (v) => { if (v) { list.value = []; correcting.value = null; void load() } })
const correcting = ref<string | null>(null)
// new answers to look at; not while one is being corrected
useLive('ai', async () => {
  if (loading.value) return
  const res = await call(useApi().GET('/ai/answers', { params: { ...inWorkspace(), query: { outcome: 'replied', review_status: 'pending', per_page: 20 } } }))
  if (correcting.value) return
  if (list.value.length <= res.data.length) next.value = res.meta?.next_cursor ?? null
  list.value = firstPageOver(list.value, res.data, !!res.meta?.next_cursor)
}, { gap: 5_000, when: () => !!open.value && !correcting.value })
const corrected = ref('')
const learn = ref(true)
const { busy, run } = useSettingsAction()
async function review(a: Answer, status: 'approved' | 'corrected' | 'rejected') {
  const teach = learn.value && status !== 'rejected'
  const ok = await run(`${status}:${a.id}`, () => call(useApi().POST('/ai/answers/{answer}/review', { params: { ...inWorkspace(), path: { answer: a.id! } }, body: { status, ...(status === 'corrected' ? { corrected_text: corrected.value.trim() } : {}), ...(status === 'rejected' ? {} : { add_to_knowledge: status === 'corrected' ? teach : false }) } })), t(`ai.review.done.${status}`))
  if (!ok) return
  list.value = list.value.filter((x) => x.id !== a.id)
  correcting.value = null
  if (status === 'corrected' && teach) emit('learned')
  if (!list.value.length && next.value) void load()
}
const start = (a: Answer) => { correcting.value = a.id ?? null; corrected.value = a.reply ?? '' }
</script>

<template>
  <UiModal v-model="open" :title="t('ai.review.title')" side>
    <p class="mb-3 text-caption text-muted">{{ t('ai.review.sub') }}</p>
    <UiSkeletonRows v-if="loading && !list.length" :rows="4" />
    <UiErrorState v-else-if="failed" compact :message="t('errors.generic')" @retry="load()" />
    <UiEmptyState v-else-if="!list.length" compact icon="check" :title="t('ai.review.empty')" />
    <ul v-else class="flex flex-col gap-3">
      <li v-for="a in list" :key="a.id" class="rounded-card border border-line p-3.5">
        <p class="text-caption text-muted">{{ t('ai.review.customer') }}</p>
        <p class="mt-0.5 break-words whitespace-pre-line" dir="auto">{{ a.customer_text }}</p>
        <p class="mt-3 text-caption text-muted">{{ t('ai.review.agent') }}</p>
        <p v-if="correcting !== a.id" class="mt-0.5 rounded-control bg-surface-sunken px-3 py-2 break-words whitespace-pre-line" dir="auto">{{ a.reply }}</p>
        <template v-else>
          <UiTextarea v-model="corrected" class="mt-1" :label="t('ai.review.better')" hide-label :rows="4" :maxlength="2000" dir="auto" />
          <UiCheckbox v-model="learn" class="mt-2.5" :label="t('ai.review.learn')" />
        </template>
        <div v-if="can('ai.answers.review')" class="mt-3 flex flex-wrap gap-2">
          <template v-if="correcting === a.id">
            <UiButton size="sm" :disabled="!corrected.trim() || corrected.trim() === a.reply?.trim()" :loading="busy === `corrected:${a.id}`" @click="review(a, 'corrected')">{{ t('ai.review.save') }}</UiButton>
            <UiButton size="sm" variant="secondary" @click="correcting = null">{{ t('ui.cancel') }}</UiButton>
          </template>
          <template v-else>
            <UiButton size="sm" variant="secondary" :loading="busy === `approved:${a.id}`" @click="review(a, 'approved')">{{ t('ai.review.approve') }}</UiButton>
            <UiButton size="sm" variant="secondary" @click="start(a)">{{ t('ai.review.correct') }}</UiButton>
            <UiButton size="sm" variant="danger-quiet" :loading="busy === `rejected:${a.id}`" @click="review(a, 'rejected')">{{ t('ai.review.reject') }}</UiButton>
          </template>
          <NuxtLink :to="`/inbox?c=${a.conversation_id}`" class="ms-auto self-center text-caption text-indigo hover:underline">{{ t('ai.review.chat') }}</NuxtLink>
        </div>
      </li>
    </ul>
    <UiPagination v-if="list.length" class="mt-3" :loaded="list.length" :has-more="!!next" :loading="loading" @load-more="load(true)" />
  </UiModal>
</template>
