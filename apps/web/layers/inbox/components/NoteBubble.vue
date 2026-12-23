<script setup lang="ts">
import type { Note } from '../composables/useInbox'
import { noteParts, type Person } from '../utils/tools'

/**
 * An internal note in the chat timeline: amber, full width and labelled, so it is never mistaken for a message the
 * customer saw. Its author may edit or delete it; owners and admins (`inbox.notes.delete_any`) may delete anyone's. The
 * text comes raw from the API and is rendered as text only.
 */
const props = defineProps<{
  note: Note
  authorName: string
  mine: boolean
  /** May delete it although someone else wrote it (owners and admins). */
  canDeleteAny?: boolean
  /** The team members this note mentions (their names become chips). */
  mentioned: Person[]
  save: (note: Note, body: string) => Promise<boolean>
}>()
const emit = defineEmits<{ remove: [Note] }>()
const { t, locale } = useI18n()

const parts = computed(() => noteParts(props.note.body, props.mentioned))
const editing = ref(false)
const draft = ref('')
const busy = ref(false)
const box = ref<{ focus: () => void } | null>(null)
async function edit() {
  draft.value = props.note.body
  editing.value = true
  await nextTick()
  box.value?.focus()
}
async function submit() {
  const body = draft.value.trim()
  if (!body || busy.value) return
  if (body === props.note.body) return void (editing.value = false)
  busy.value = true
  try {
    if (await props.save(props.note, body)) editing.value = false
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <article class="flex gap-2.5" :aria-label="t('inbox.notes.by', { name: authorName })">
    <span class="max-md:hidden" aria-hidden="true"><UiAvatar :id="note.author_id" :name="authorName" size="xs" /></span>
    <div class="min-w-0 flex-1 md:max-w-[min(36rem,80%)]">
      <p class="mb-1 flex flex-wrap items-baseline gap-x-1.5 text-caption text-muted">
        <span class="font-semibold text-ink" dir="auto">{{ authorName }}</span>
        <span class="inline-flex items-center gap-1 font-medium text-warning"><UiIcon name="eyeOff" :size="12" class="self-center" />{{ t('inbox.notes.label') }}</span>
        <span>· <time :datetime="note.created_at" dir="ltr">{{ clockTime(note.created_at, locale) }}</time></span>
        <span v-if="note.edited_at">· {{ t('inbox.notes.edited') }}</span>
      </p>
      <div class="rounded-card border border-warning/30 bg-warning-bg px-3 py-2">
        <form v-if="editing" @submit.prevent="submit" @keydown.esc.stop="editing = false">
          <UiTextarea ref="box" v-model="draft" :label="t('inbox.notes.editLabel')" hide-label :rows="3" :maxlength="4000" dir="auto" />
          <div class="mt-2 flex justify-end gap-2">
            <UiButton variant="ghost" size="sm" :disabled="busy" @click="editing = false">{{ t('ui.cancel') }}</UiButton>
            <UiButton type="submit" size="sm" :loading="busy" :disabled="!draft.trim() || draft.length > 4000">{{ t('inbox.notes.saveEdit') }}</UiButton>
          </div>
        </form>
        <template v-else>
          <p class="leading-relaxed break-words whitespace-pre-wrap text-ink" dir="auto"><template v-for="(p, i) in parts" :key="i"><span v-if="p.mention" class="font-semibold text-indigo">{{ p.text }}</span><template v-else>{{ p.text }}</template></template></p>
          <p v-if="mine || canDeleteAny" class="mt-0.5 flex justify-end gap-4 text-caption">
            <button v-if="mine" type="button" class="relative font-semibold text-warning underline hit-44" @click="edit">{{ t('inbox.notes.edit') }}</button>
            <button type="button" class="relative text-muted underline hit-44" @click="emit('remove', note)">{{ t('inbox.notes.delete') }}</button>
          </p>
        </template>
      </div>
    </div>
  </article>
</template>
