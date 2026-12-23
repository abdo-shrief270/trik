<script setup lang="ts">
import type { components } from '~/types/api'
import { idempotencyKeeper } from '../../inbox/utils/templates'
import { mentionIds, mentionQuery, noteParts, type Person } from '../../inbox/utils/tools'

/**
 * The team's notes about a customer, on their page (W11): the internal notes of their conversation, the newest first,
 * and a box to add one. `@` names a teammate, who is told. Notes are never sent to the customer.
 */
type Note = components['schemas']['InboxNote']
const props = defineProps<{ conversationId: string; people: Person[] }>()
const emit = defineEmits<{ added: [] }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const mayAdd = computed(() => can('inbox.notes.create') && !session.suspended)
const id = useId()

const list = useCursorPages<Note>(async (cursor) => {
  const res = await call(useApi().GET('/inbox/conversations/{conversation}/notes', { params: { ...inWorkspace(), path: { conversation: props.conversationId }, query: { per_page: 3, ...(cursor ? { cursor } : {}) } } }))
  return { data: res.data ?? [], next: res.meta?.next_cursor ?? null }
}, () => props.conversationId)
onRealtime((e) => {
  if ((e.type === 'note.created' || e.type === 'note.updated' || e.type === 'note.deleted') && e.conversation_id === props.conversationId) void list.reload(true)
})
const nameOf = (author: string | null | undefined) => props.people.find((p) => p.id === author)?.name ?? t('customers.notes.teammate')
const partsOf = (n: Note) => noteParts(n.body, props.people.filter((p) => n.mentions?.includes(p.id)))

const draft = ref('')
const caret = ref(0)
const box = ref<HTMLTextAreaElement | null>(null)
const saving = ref(false)
const failure = ref('')
const keys = idempotencyKeeper()
const track = () => (caret.value = box.value?.selectionStart ?? draft.value.length)
const asking = computed(() => mentionQuery(draft.value, caret.value))
const suggested = computed(() => {
  const q = asking.value?.query.toLowerCase()
  return q === undefined ? [] : props.people.filter((p) => p.id !== session.user?.id && p.name.toLowerCase().includes(q)).slice(0, 5)
})
async function mention(p: Person) {
  const at = asking.value
  if (!at) return
  const before = `${draft.value.slice(0, at.start)}@${p.name} `
  draft.value = before + draft.value.slice(caret.value)
  await nextTick()
  box.value?.focus()
  box.value?.setSelectionRange(before.length, before.length)
  track()
}
async function save() {
  const body = draft.value.trim()
  if (!body || saving.value) return
  saving.value = true
  failure.value = ''
  const payload = { body, mentions: mentionIds(body, props.people).slice(0, 10) }
  const conversation = props.conversationId
  try {
    await call(useApi().POST('/inbox/conversations/{conversation}/notes', { params: { path: { conversation }, header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor([conversation, payload]) } }, body: payload }))
    keys.reset()
    draft.value = ''
    void list.reload(true)
    emit('added')
  } catch (e) {
    failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="rounded-card border border-line px-4 py-3" :aria-labelledby="id">
    <h2 :id="id" class="font-semibold">{{ t('customers.notes.title') }} <span class="ms-1 text-caption font-normal text-muted">{{ t('customers.notes.sub') }}</span></h2>
    <UiSkeleton v-if="list.loading.value" class="mt-2.5 h-14 w-full" />
    <p v-else-if="list.error.value" class="mt-2 flex items-center justify-between gap-2 text-muted">{{ t('customers.notes.failed') }}<UiButton size="sm" variant="secondary" @click="list.reload()">{{ t('ui.error.retry') }}</UiButton></p>
    <p v-else-if="!list.rows.value.length" class="mt-2 text-muted">{{ t('customers.notes.none') }}</p>
    <ul v-else class="mt-2.5 space-y-2.5">
      <li v-for="n in list.rows.value" :key="n.id" class="flex gap-2.5">
        <UiAvatar :id="n.author_id" :name="nameOf(n.author_id)" size="xs" />
        <div class="min-w-0 flex-1 rounded-card border border-warning/30 bg-warning-bg px-3 py-2">
          <p class="text-caption text-muted"><bdi>{{ nameOf(n.author_id) }}</bdi> · <time :datetime="n.created_at">{{ relativeTime(n.created_at, locale) }}</time></p>
          <p class="break-words whitespace-pre-wrap" dir="auto"><template v-for="(p, i) in partsOf(n)" :key="i"><span v-if="p.mention" class="font-semibold text-indigo">{{ p.text }}</span><template v-else>{{ p.text }}</template></template></p>
        </div>
      </li>
    </ul>
    <button v-if="list.hasMore.value" type="button" class="relative mt-2 text-caption font-medium text-indigo hit-44 hover:underline" :disabled="list.loadingMore.value" @click="list.more">{{ t('customers.notes.more') }}</button>

    <form v-if="mayAdd" class="mt-3" @submit.prevent="save">
      <div class="flex items-end gap-2">
        <textarea ref="box" v-model="draft" rows="1" maxlength="4000" dir="auto" :aria-label="t('customers.notes.add')" :placeholder="t('customers.notes.placeholder')" class="field-sizing-content max-h-40 min-h-9 min-w-0 flex-1 resize-none rounded-control border border-line-strong bg-surface px-3 py-1.5 outline-none placeholder:text-muted focus:border-indigo focus:shadow-focus max-md:min-h-11 max-md:text-base" @input="track" @click="track" @keyup="track" />
        <UiButton type="submit" variant="secondary" :loading="saving" :disabled="!draft.trim()">{{ t('customers.notes.add') }}</UiButton>
      </div>
      <div v-if="suggested.length" class="mt-1.5 flex flex-wrap gap-1.5" role="group" :aria-label="t('inbox.mentions.pick')">
        <UiButton v-for="p in suggested" :key="p.id" size="sm" variant="secondary" @click="mention(p)"><bdi>@{{ p.name }}</bdi></UiButton>
      </div>
      <p v-if="failure" class="mt-1.5 text-caption text-danger" role="alert">{{ failure }}</p>
    </form>
  </section>
</template>
