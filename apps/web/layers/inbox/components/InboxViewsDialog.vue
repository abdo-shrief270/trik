<script setup lang="ts">
import type { InboxView } from '../composables/useInboxTools'

/**
 * "Save this view": a name, what is saved with it (the queue, the filters, the search), and the views there are, to
 * open, rename or delete. Opened by the "+" beside Saved views and by the star in the phone's filters.
 */
const props = defineProps<{
  /** What a saved view would keep now, in words. */
  keeps: string[]
  /** A channel is chosen: no view keeps it. */
  channel?: boolean
  views: InboxView[]
  activeView: string | null
  saveView: (name: string) => Promise<string | null>
  renameView: (id: string, name: string) => Promise<string | null>
}>()
const emit = defineEmits<{ apply: [InboxView]; remove: [InboxView] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()

const name = ref('')
const renaming = ref<string | null>(null)
const busy = ref(false)
const error = ref('')
const field = ref<{ focus: () => void } | null>(null)
watch(open, (v) => { if (v) reset() })
function reset() {
  name.value = ''
  renaming.value = null
  error.value = ''
}
async function startRename(v: InboxView) {
  renaming.value = v.id
  name.value = v.name
  error.value = ''
  await nextTick()
  field.value?.focus()
}
async function submit() {
  const value = name.value.trim()
  if (!value || busy.value) return
  busy.value = true
  error.value = ''
  try {
    const failed = renaming.value ? await props.renameView(renaming.value, value) : await props.saveView(value)
    if (failed) return void (error.value = failed)
    if (!renaming.value) open.value = false
    reset()
  } finally {
    busy.value = false
  }
}
const full = computed(() => props.views.length >= 20)
function apply(v: InboxView) {
  emit('apply', v)
  open.value = false
}
</script>

<template>
  <UiModal v-model="open" :title="t(renaming ? 'inbox.views.renameTitle' : 'inbox.views.saveTitle')">
    <form id="inbox-view" class="flex flex-col gap-4" @submit.prevent="submit">
      <UiInput ref="field" v-model="name" dir="auto" :label="t(renaming ? 'inbox.views.renameLabel' : 'inbox.views.name')" :placeholder="t('inbox.views.placeholder')" :error="error || undefined" :hint="!renaming && full ? t('inbox.views.full') : undefined" :disabled="!renaming && full" />
      <div v-if="!renaming" data-view-keeps>
        <p class="pb-1.5 text-caption font-semibold">{{ t('inbox.views.keeps') }}</p>
        <ul class="flex flex-wrap gap-1.5"><li v-for="k in keeps" :key="k"><UiChip tone="info">{{ k }}</UiChip></li></ul>
        <p v-if="channel" class="mt-1.5 text-caption text-muted">{{ t('inbox.views.noChannel') }}</p>
      </div>
    </form>
    <section v-if="views.length && !renaming" class="mt-4 border-t border-line pt-3">
      <h3 class="mb-1 flex items-center gap-1 text-caption font-medium text-muted">
        {{ t('inbox.views.saved') }}<span>· {{ t('inbox.views.count', { n: views.length, max: 20 }) }}</span><UiHelp :title="t('help.views.title')" :text="t('help.views.body')" />
      </h3>
      <ul>
        <li v-for="v in views" :key="v.id" class="flex items-center gap-0.5">
          <button type="button" class="flex min-h-9 min-w-0 flex-1 items-center gap-2 rounded-control px-1.5 text-start hover:bg-surface-hover max-md:min-h-11" :aria-pressed="activeView === v.id" data-view @click="apply(v)">
            <span class="truncate" :class="activeView === v.id ? 'font-semibold text-indigo' : ''" dir="auto">{{ v.name }}</span>
          </button>
          <UiButton icon="edit" variant="ghost" size="sm" :label="t('inbox.views.rename', { name: v.name })" @click="startRename(v)" />
          <UiButton icon="trash" variant="ghost" size="sm" :label="t('inbox.views.delete', { name: v.name })" @click="emit('remove', v)" />
        </li>
      </ul>
    </section>
    <template #footer>
      <UiButton variant="secondary" @click="renaming ? reset() : (open = false)">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" form="inbox-view" :loading="busy" :disabled="!name.trim() || name.trim().length > 60 || (!renaming && full)">{{ t(renaming ? 'inbox.views.renameSave' : 'inbox.views.save') }}</UiButton>
    </template>
  </UiModal>
</template>
