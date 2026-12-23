<script setup lang="ts">
import type { SettingsColumn } from '../utils/phoneTable'
import type { components } from '~/types/api'

/**
 * S20, knowledge (#256): pages of the seller's site, text or CSV documents, questions and answers, and corrected
 * replies. Reading a source runs in the background: the list is read again while one is being read.
 */
type Source = components['schemas']['AiKnowledgeSource']
defineProps<{ canManage: boolean }>()
const emit = defineEmits<{ count: [number] }>()
const { t, te, locale } = useI18n()
const session = useSessionStore()
const confirm = useConfirm()
const when = useWhen()
const { can } = usePermissions()
const MAX = 200
const list = ref<Source[]>([])
const loading = ref(true)
const failed = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined
let polls = 0
async function load(quiet = false) {
  const ws = session.workspaceId
  clearTimeout(timer)
  if (!quiet) { loading.value = true; polls = 0 }
  failed.value = false
  try {
    const all: Source[] = []
    let cursor: string | undefined
    do {
      const res = await call(useApi().GET('/ai/knowledge', { params: { ...inWorkspace(), query: { per_page: 100, ...(cursor ? { cursor } : {}) } } }))
      all.push(...res.data)
      cursor = res.meta?.next_cursor ?? undefined
    } while (cursor && all.length < MAX)
    if (ws !== session.workspaceId) return
    list.value = all
    emit('count', all.length)
    if (all.some((s) => s.status === 'pending') && polls++ < 20) timer = setTimeout(() => void load(true), 4000)
  } catch {
    failed.value = !quiet
  } finally {
    loading.value = false
  }
}
watch(() => session.workspaceId, () => { list.value = []; void load() }, { immediate: true })
onBeforeUnmount(() => clearTimeout(timer))

const { busy, run, message } = useSettingsAction()
const again = (s: Source) => run(`refresh:${s.id}`, async () => {
  const res = await call(useApi().POST('/ai/knowledge/{source}/refresh', { params: { ...inWorkspace(), path: { source: s.id! } } }))
  list.value = list.value.map((x) => (x.id === s.id ? res.data : x))
  polls = 0
  clearTimeout(timer)
  timer = setTimeout(() => void load(true), 3000)
}, t('ai.knowledge.reading'))
async function remove(s: Source) {
  if (!(await confirm({ title: t('ai.knowledge.removeTitle', { name: s.title || s.question || '' }), body: t('ai.knowledge.removeBody'), confirmLabel: t('settingsUi.delete'), tone: 'danger' }))) return
  await run(`remove:${s.id}`, async () => {
    await call(useApi().DELETE('/ai/knowledge/{source}', { params: { ...inWorkspace(), path: { source: s.id! } } }))
    list.value = list.value.filter((x) => x.id !== s.id)
    emit('count', list.value.length)
  }, t('ai.knowledge.removed'))
}

// ---- add one
const adding = ref<'url' | 'document' | 'faq' | null>(null)
const form = reactive({ title: '', url: '', question: '', answer: '' })
const file = ref<File | null>(null)
const problem = ref('')
let once = inWorkspaceOnce()
function start(kind: 'url' | 'document' | 'faq') {
  Object.assign(form, { title: '', url: '', question: '', answer: '' })
  file.value = null
  problem.value = ''
  once = inWorkspaceOnce()
  adding.value = kind
}
const invalid = () => (adding.value === 'url' && !/^https:\/\/\S+\.\S+/i.test(form.url.trim()) ? 'url' : adding.value === 'document' && !file.value ? 'file' : adding.value === 'faq' && (!form.question.trim() || !form.answer.trim()) ? 'faq' : null)
async function add() {
  const wrong = invalid()
  problem.value = wrong ? t(`ai.knowledge.wrong.${wrong}`) : ''
  if (wrong) return
  await run('add', async () => {
    const api = useApi()
    let media: string | null = null
    if (adding.value === 'document') {
      const f = file.value!
      const up = await call(api.POST('/media', {
        params: inWorkspaceOnce() as never, body: { file: f as unknown as string, kind: 'document' },
        bodySerializer: () => { const data = new FormData(); data.append('file', f, f.name); data.append('kind', 'document'); return data },
      }))
      media = up.data.id
    }
    const kind = adding.value!
    const res = await call(api.POST('/ai/knowledge', { params: once, body: { kind, title: form.title.trim() || (kind === 'document' ? file.value?.name.slice(0, 255) : null) || null, ...(kind === 'url' ? { url: form.url.trim() } : kind === 'faq' ? { question: form.question.trim(), answer: form.answer.trim() } : { media_id: media }) } }))
    list.value = [res.data, ...list.value]
    emit('count', list.value.length)
    adding.value = null
    polls = 0
    clearTimeout(timer)
    timer = setTimeout(() => void load(true), 3000)
  }, t('ai.knowledge.added'), (e) => {
    const code = e instanceof ApiError ? e.code : ''
    problem.value = te(`ai.knowledge.errors.${code}`) ? t(`ai.knowledge.errors.${code}`) : message(e)
    once = inWorkspaceOnce()
    return true
  })
}
const columns = computed<SettingsColumn[]>(() => [
  { id: 'source', label: t('ai.knowledge.source'), primary: true }, { id: 'kind', label: t('ai.knowledge.kindHead') }, { id: 'status', phone: 'chip', label: t('settingsUi.status') }, { id: 'pieces', phone: 'line', phoneLabel: true, label: t('ai.knowledge.pieces'), numeric: true }, { id: 'at', phoneLabel: true, label: t('ai.knowledge.refreshed') },
  { id: 'actions', label: t('rates.actions'), hideLabel: true, align: 'end', class: 'w-px whitespace-nowrap' },
])
const statusOf = (s: Source) => (s.status === 'failed' ? (te(`ai.knowledge.errors.${s.error}`) ? t(`ai.knowledge.errors.${s.error}`) : t('ai.knowledge.status.failed')) : t(`ai.knowledge.status.${s.status ?? 'pending'}`))
</script>

<template>
  <SettingsCard id="knowledge" :title="t('ai.knowledge.title')" :description="t('ai.knowledge.sub')">
    <SettingsTable :caption="t('ai.knowledge.title')" :columns="columns" :rows="list" :stack-below="600" :loading="loading && !list.length" :error="failed" :skeleton-rows="3">
      <template #cell-source="{ row }"><bdi class="line-clamp-2 font-medium">{{ row.question || row.title || row.url }}</bdi><span class="line-clamp-2 text-caption font-normal break-words text-muted"><bdi v-if="row.kind === 'url'" dir="ltr">{{ row.url?.replace(/^https?:\/\//, '') }}</bdi><bdi v-else-if="row.answer">{{ row.answer }}</bdi></span></template>
      <template #cell-kind="{ row }">{{ t(`ai.knowledge.kind.${row.kind ?? 'faq'}`) }}</template>
      <template #cell-status="{ row }"><UiChip v-if="row.status !== 'failed'" :tone="row.status === 'ready' ? 'ok' : 'info'">{{ statusOf(row) }}</UiChip><span v-else class="text-caption text-danger">{{ statusOf(row) }}</span></template>
      <template #cell-pieces="{ row }">{{ formatNumber(row.chunk_count ?? 0, locale) }}</template>
      <template #cell-at="{ row }">{{ when(row.refreshed_at) || '—' }}</template>
      <template #cell-actions="{ row }">
        <template v-if="canManage">
          <UiButton v-if="row.kind === 'url' || row.kind === 'document'" icon="refresh" size="sm" variant="ghost" :label="t('ai.knowledge.again', { name: row.title ?? '' })" :loading="busy === `refresh:${row.id}`" :disabled="row.status === 'pending'" @click="again(row)" />
          <UiButton icon="trash" size="sm" variant="ghost" :label="t('ai.knowledge.remove', { name: row.title ?? row.question ?? '' })" :loading="busy === `remove:${row.id}`" @click="remove(row)" />
        </template>
        <span v-else />
      </template>
      <template #empty><UiEmptyState compact icon="note" :title="t('ai.knowledge.empty')" :body="t('ai.knowledge.emptyBody')" /></template>
      <template #error><UiErrorState compact :message="t('errors.generic')" @retry="load()" /></template>
    </SettingsTable>
    <template #footer>
      <div class="flex flex-wrap items-center gap-2">
        <span class="min-w-0 flex-1 basis-60">{{ t('ai.knowledge.count', { n: formatNumber(list.length, locale), max: MAX }) }}</span>
        <template v-if="canManage">
          <UiButton size="sm" variant="secondary" :disabled="list.length >= MAX" @click="start('url')"><UiIcon name="plus" :size="14" />{{ t('ai.knowledge.kind.url') }}</UiButton>
          <UiButton v-if="can('inbox.conversations.reply')" size="sm" variant="secondary" :disabled="list.length >= MAX" @click="start('document')"><UiIcon name="plus" :size="14" />{{ t('ai.knowledge.kind.document') }}</UiButton>
          <UiButton size="sm" variant="secondary" :disabled="list.length >= MAX" data-new-faq @click="start('faq')"><UiIcon name="plus" :size="14" />{{ t('ai.knowledge.kind.faq') }}</UiButton>
        </template>
      </div>
    </template>
  </SettingsCard>
  <UiModal :model-value="adding !== null" :title="adding ? t(`ai.knowledge.kind.${adding}`) : ''" @update:model-value="adding = $event ? adding : null">
    <form id="knowledge-form" class="flex flex-col gap-3" novalidate @submit.prevent="add">
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
      <template v-if="adding === 'url'">
        <UiInput v-model="form.url" type="url" inputmode="url" dir="ltr" placeholder="https://" maxlength="2048" :label="t('ai.knowledge.url')" :hint="t('ai.knowledge.urlHint')" required />
        <UiInput v-model="form.title" :label="t('ai.knowledge.name')" maxlength="255" dir="auto" />
      </template>
      <template v-else-if="adding === 'document'">
        <label class="flex flex-col gap-1.5 text-caption font-medium">{{ t('ai.knowledge.file') }}<input type="file" accept=".txt,.csv,text/plain,text/csv" class="text-body font-normal file:me-3 file:rounded-control file:border file:border-line-strong file:bg-surface file:px-3 file:py-1.5" @change="file = ($event.target as HTMLInputElement).files?.[0] ?? null"></label>
        <p class="text-caption text-muted">{{ t('ai.knowledge.fileHint') }}</p>
        <UiInput v-model="form.title" :label="t('ai.knowledge.name')" maxlength="255" dir="auto" />
      </template>
      <template v-else>
        <UiTextarea v-model="form.question" :label="t('ai.knowledge.question')" :rows="2" :maxlength="2000" dir="auto" />
        <UiTextarea v-model="form.answer" :label="t('ai.knowledge.answer')" :rows="4" :maxlength="4000" dir="auto" />
      </template>
    </form>
    <template #footer><UiButton variant="secondary" @click="adding = null">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="knowledge-form" :loading="busy === 'add'">{{ t('ai.knowledge.add') }}</UiButton></template>
  </UiModal>
</template>
