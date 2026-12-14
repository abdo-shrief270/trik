<script setup lang="ts">
import type { InboxTag } from '../composables/useInboxTools'
import { tagDot, toggleTag, type TagColor } from '../utils/tools'

/**
 * Tick tags from the workspace's catalogue. `mode`: `set` (a conversation's tags: starts from `selected`, at most 10),
 * `add` / `remove` (bulk: the tags to put on or take off the ticked conversations). With `canManage` a new tag can be
 * created in place (inbox.tags.manage).
 */
const props = withDefaults(defineProps<{ tags: InboxTag[]; selected?: string[]; mode?: 'set' | 'add' | 'remove'; canManage?: boolean; busy?: boolean }>(), {
  selected: () => [], mode: 'set', canManage: false, busy: false,
})
const emit = defineEmits<{ apply: [string[]]; created: [] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()

const ticked = ref<string[]>([])
const find = ref('')
watch(open, (v) => {
  if (!v) return
  ticked.value = props.mode === 'set' ? [...props.selected] : []
  find.value = ''
  name.value = ''
  error.value = ''
})
const shown = computed(() => {
  const q = find.value.trim().toLowerCase()
  return q ? props.tags.filter((tag) => tag.name.toLowerCase().includes(q)) : props.tags
})
const full = computed(() => ticked.value.length >= 10)
const changed = computed(() => (props.mode === 'set' ? [...ticked.value].sort().join() !== [...props.selected].sort().join() : ticked.value.length > 0))

// A new tag, created here and ticked at once.
const name = ref('')
const color = ref<TagColor>('blue')
const creating = ref(false)
const error = ref('')
async function create() {
  const value = name.value.trim()
  if (!value || creating.value) return
  creating.value = true
  error.value = ''
  try {
    const res = await call(useApi().POST('/inbox/tags', { params: inWorkspace(), body: { name: value, color: color.value } }))
    emit('created')
    ticked.value = toggleTag(ticked.value, res.data.id)
    name.value = ''
  } catch (e) {
    if (e instanceof ApiError && (e.code === 'tag-exists' || e.code === 'too-many-tags')) error.value = t(`inbox.tags.errors.${e.code}`)
    else if (e instanceof ApiError && e.status === 422) error.value = t('inbox.tags.errors.invalid')
    else toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    creating.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" :title="t(`inbox.tags.title.${mode}`)" size="sm" :dismissible="!busy">
    <UiSearchField v-if="tags.length > 8" v-model="find" class="mb-3" :label="t('inbox.tags.find')" :placeholder="t('inbox.tags.find')" />
    <p v-if="!tags.length" class="text-body text-muted">{{ t(canManage ? 'inbox.tags.emptyManage' : 'inbox.tags.empty') }}</p>
    <ul v-else class="max-h-64 space-y-0.5 overflow-y-auto" :aria-label="t('inbox.tags.label')">
      <li v-for="tag in shown" :key="tag.id">
        <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-control px-2 hover:bg-paper" :class="!ticked.includes(tag.id) && full && mode === 'set' ? 'opacity-50' : ''">
          <input type="checkbox" class="size-4 accent-indigo" :checked="ticked.includes(tag.id)" :disabled="!ticked.includes(tag.id) && full && mode === 'set'" @change="ticked = toggleTag(ticked, tag.id)">
          <span class="size-2.5 shrink-0 rounded-chip" :class="tagDot(tag.color)" aria-hidden="true" />
          <span class="min-w-0 flex-1 truncate" dir="auto">{{ tag.name }}</span>
        </label>
      </li>
      <li v-if="!shown.length" class="px-2 py-2 text-sm text-muted">{{ t('inbox.tags.noMatch') }}</li>
    </ul>
    <p v-if="mode === 'set'" class="mt-2 text-caption text-muted">{{ t('inbox.tags.max') }}</p>

    <form v-if="canManage" class="mt-4 border-t border-line pt-4" @submit.prevent="create">
      <UiInput v-model="name" :label="t('inbox.tags.newName')" :placeholder="t('inbox.tags.newPlaceholder')" :error="error || undefined" dir="auto" />
      <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
        <TagColorPicker v-model="color" />
        <UiButton type="submit" size="sm" variant="secondary" :loading="creating" :disabled="!name.trim() || name.trim().length > 40">{{ t('inbox.tags.create') }}</UiButton>
      </div>
    </form>
    <template #footer>
      <UiButton variant="secondary" :disabled="busy" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton :loading="busy" :disabled="!changed" @click="emit('apply', ticked)">{{ t(`inbox.tags.apply.${mode}`) }}</UiButton>
    </template>
  </UiModal>
</template>
