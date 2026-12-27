<script setup lang="ts">
import type { components } from '~/types/api'

/**
 * Coaching notes (#279): what a supervisor writes for an agent, seen by supervisors and that agent only. `agent`: a
 * supervisor's list for someone, with a box to write in; without it, the notes written for the person signed in.
 */
type Note = components['schemas']['CoachingNote']
const props = withDefaults(defineProps<{ agent?: string; name?: string }>(), { agent: undefined, name: '' })
const { t, locale } = useReportText()
const session = useSessionStore()
const toast = useToast()
const confirm = useConfirm()
const { nameOf } = useTeamPeople()
const notes = ref<Note[]>([])
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
const text = ref('')
let run = 0
async function load(older = false) {
  const mine = ++run
  loading.value = true
  failed.value = false
  const query = { per_page: 5, ...(older && next.value ? { before: next.value } : {}) }
  try {
    const res = props.agent
      ? await call(useApi().GET('/team/supervision/agents/{user}/notes', { params: { ...inWorkspace(), path: { user: props.agent }, query } }))
      : await call(useApi().GET('/team/me/coaching-notes', { params: { ...inWorkspace(), query } }))
    if (mine !== run) return
    notes.value = older ? [...notes.value, ...res.data] : res.data
    next.value = res.meta.next_before
  } catch {
    if (mine === run && (older || !notes.value.length)) failed.value = true
  } finally {
    if (mine === run) loading.value = false
  }
}
// a note half written for one person must not end up under another
watch(() => [props.agent, session.workspaceId], () => { notes.value = []; next.value = null; text.value = ''; void load() }, { immediate: true })
// a new one for this person shows while they look at their page
onRealtime((e) => !props.agent && ((e.type === 'coaching_note.created' && e.workspace_id === session.workspaceId) || e.type === 'resync') && void load())

const attempt = useAttempt((key: string, user: string, body: string) => call(useApi().POST('/team/supervision/agents/{user}/notes', { params: { path: { user }, header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body: { body } })))
const saving = attempt.busy
async function save() {
  const user = props.agent
  const body = text.value.trim()
  if (!body || !user) return
  try {
    const res = await attempt.run(user, body)
    if (!res || user !== props.agent) return
    notes.value = [res.data, ...notes.value]
    text.value = ''
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  }
}
async function remove(n: Note) {
  if (!(await confirm({ title: t('reports.live.notes.deleteTitle'), body: t('reports.live.notes.deleteBody'), confirmLabel: t('reports.live.notes.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/team/supervision/notes/{note}', { params: { ...inWorkspace(), path: { note: n.id } } }))
    notes.value = notes.value.filter((x) => x.id !== n.id)
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  }
}
</script>

<template>
  <section class="rounded-card border border-line bg-surface px-3.5 py-3" :aria-label="t('reports.live.notes.title')">
    <h3 class="font-semibold">{{ t('reports.live.notes.title') }}</h3>
    <UiSkeletonRows v-if="loading && !notes.length" shape="lines" :rows="2" class="mt-2" />
    <p v-else-if="failed && !notes.length" class="mt-1.5 text-danger">{{ t('errors.generic') }} <button type="button" class="relative text-indigo hit-44" @click="load()">{{ t('inbox.retry') }}</button></p>
    <p v-else-if="!notes.length" class="mt-1.5 text-muted">{{ t(agent ? 'reports.live.notes.none' : 'reports.live.notes.noneMine') }}</p>
    <ul class="mt-2 space-y-2.5">
      <li v-for="n in notes" :key="n.id" class="border-s-2 border-indigo-soft ps-2.5">
        <p class="flex items-center justify-between gap-2 text-caption text-muted"><span><bdi>{{ n.author_id === session.user?.id ? session.user?.name : nameOf(n.author_id) }}</bdi> · {{ formatDate(n.created_at, locale, 'short') }}</span><UiButton v-if="agent && n.author_id === session.user?.id" icon="trash" size="sm" variant="ghost" :label="t('reports.live.notes.delete')" @click="remove(n)" /></p>
        <p class="break-words whitespace-pre-wrap" dir="auto">{{ n.body }}</p>
        <NuxtLink v-if="n.conversation_id" :to="{ path: '/inbox', query: { c: n.conversation_id } }" class="relative text-caption text-indigo hit-44 hover:underline">{{ t('reports.quality.openChat') }}</NuxtLink>
      </li>
    </ul>
    <UiButton v-if="next" class="mt-2 text-indigo" size="sm" variant="ghost" :loading="loading" @click="load(true)">{{ t('reports.live.notes.older') }}</UiButton>
    <form v-if="agent" class="mt-3 space-y-2" @submit.prevent="save">
      <UiTextarea v-model="text" hide-label :label="t('reports.live.notes.write', { name })" :placeholder="t('reports.live.notes.write', { name })" :maxlength="4000" :rows="3" />
      <div class="flex flex-wrap items-center justify-between gap-2"><p class="min-w-0 flex-1 basis-36 text-caption text-muted">{{ t('reports.live.notes.private') }}</p><UiButton type="submit" size="sm" variant="secondary" class="max-md:h-10 max-md:w-full" :disabled="!text.trim()" :loading="saving">{{ t('reports.live.notes.save') }}</UiButton></div>
    </form>
  </section>
</template>
