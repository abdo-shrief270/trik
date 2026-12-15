<script setup lang="ts">
import type { InboxTag, InboxView } from '../composables/useInboxTools'
import type { Team } from '~/composables/useTeams'
import type { components } from '~/types/api'
import { PRIORITIES, narrowingCount, type InboxViewState, type Priority } from '../utils/tools'

/**
 * The inbox's filters and saved views, in one sheet (a drawer from `md`, a bottom sheet on a phone): unread only,
 * past the response target, priority, tag, team, WhatsApp number, and the person's saved views (apply, rename, delete, save the current filters as a new one).
 */
const props = defineProps<{
  state: InboxViewState
  tags: InboxTag[]
  /** The workspace's teams (empty: no teams, or this person can't see them: the team filter hides). */
  teams?: Team[]
  /** The connected WhatsApp numbers, when there is more than one (#267): the number filter shows. */
  numbers?: components['schemas']['WhatsAppNumber'][]
  views: InboxView[]
  /** The saved view the current filters match, if any. */
  activeView: string | null
  saveView: (name: string) => Promise<string | null>
  renameView: (id: string, name: string) => Promise<string | null>
}>()
const emit = defineEmits<{ change: [Partial<InboxViewState>]; apply: [InboxView]; remove: [InboxView]; clear: [] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()

const priority = computed({
  get: () => props.state.priority as string[],
  set: (v: string | string[] | undefined) => emit('change', { priority: PRIORITIES.filter((p) => Array.isArray(v) && v.includes(p)) as Priority[] }),
})
const tag = computed({
  get: () => props.state.tag ?? 'any',
  set: (v: string | string[] | undefined) => emit('change', { tag: typeof v === 'string' && v !== 'any' ? v : null }),
})
const unread = computed({ get: () => props.state.unread, set: (v: boolean) => emit('change', { unread: v }) })
const overdue = computed({ get: () => !!props.state.overdue, set: (v: boolean) => emit('change', { overdue: v }) })
const team = computed({
  get: () => props.state.team ?? 'any',
  set: (v: string | string[] | undefined) => emit('change', { team: typeof v === 'string' && v !== 'any' ? v : null }),
})

const number = computed({
  get: () => props.state.number ?? 'any',
  set: (v: string | string[] | undefined) => emit('change', { number: typeof v === 'string' && v !== 'any' ? v : null }),
})
const numberName = (n: components['schemas']['WhatsAppNumber']) => n.label?.trim() || n.display_phone_number || n.external_id || ''

// Save the current filters under a name, or rename a view: one small form for both.
const name = ref('')
const renaming = ref<string | null>(null)
const busy = ref(false)
const error = ref('')
const field = ref<{ focus: () => void } | null>(null)
watch(open, () => {
  name.value = ''
  renaming.value = null
  error.value = ''
})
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
    if (failed) error.value = failed
    else {
      name.value = ''
      renaming.value = null
    }
  } finally {
    busy.value = false
  }
}
const full = computed(() => props.views.length >= 20)
</script>

<template>
  <UiSheet v-model="open" :title="t('inbox.views.sheetTitle')">
    <div class="space-y-6">
      <UiSwitch v-model="unread" :label="t('inbox.unreadOnlyLong')" />
      <UiSwitch v-model="overdue" :label="t('inbox.due.filterLong')" :description="t('inbox.due.filterHint')" data-filter="overdue" />

      <section>
        <h3 class="mb-2 text-sm font-semibold">{{ t('inbox.priority.label') }}</h3>
        <UiFilterChips v-model="priority" multiple wrap :label="t('inbox.priority.filter')" :chips="PRIORITIES.map((p) => ({ id: p, label: t(`inbox.priority.${p}`) }))" />
      </section>

      <section>
        <h3 class="mb-2 text-sm font-semibold">{{ t('inbox.tags.label') }}</h3>
        <UiFilterChips v-if="tags.length" v-model="tag" wrap :label="t('inbox.tags.filter')" :chips="[{ id: 'any', label: t('inbox.tags.any') }, ...tags.map((x) => ({ id: x.id, label: x.name }))]" />
        <p v-else class="text-sm text-muted">{{ t('inbox.tags.empty') }}</p>
      </section>

      <section v-if="teams?.length" data-filter="team">
        <h3 class="mb-2 text-sm font-semibold">{{ t('inbox.team.label') }}</h3>
        <UiFilterChips v-model="team" wrap :label="t('inbox.team.filter')" :chips="[{ id: 'any', label: t('inbox.team.any') }, ...teams.map((x) => ({ id: x.id, label: x.name })), { id: 'none', label: t('inbox.team.none') }]" />
      </section>

      <section v-if="numbers?.length" data-filter="number">
        <h3 class="mb-2 text-sm font-semibold">{{ t('inbox.number.label') }}</h3>
        <UiFilterChips v-model="number" wrap :label="t('inbox.number.filter')" :chips="[{ id: 'any', label: t('inbox.number.any') }, ...numbers.map((x) => ({ id: x.id ?? '', label: x.test ? `${numberName(x)} (${t('whatsapp.list.test')})` : numberName(x) }))]" />
      </section>

      <section>
        <h3 class="mb-1 flex items-center gap-1 text-sm font-semibold">{{ t('inbox.views.saved') }}<UiHelp :title="t('help.views.title')" :text="t('help.views.body')" /></h3>
        <p v-if="!views.length" class="text-sm text-muted">{{ t('inbox.views.none') }}</p>
        <ul v-else class="divide-y divide-line">
          <li v-for="v in views" :key="v.id" class="flex items-center gap-1 py-1">
            <button type="button" class="flex min-h-11 min-w-0 flex-1 items-center gap-2 rounded-control px-2 text-start hover:bg-paper" :aria-pressed="activeView === v.id" @click="emit('apply', v); open = false">
              <UiIcon :name="activeView === v.id ? 'check' : 'filter'" :size="16" :class="activeView === v.id ? 'text-indigo' : 'text-muted'" />
              <span class="truncate" :class="activeView === v.id ? 'font-semibold text-indigo-strong' : ''" dir="auto">{{ v.name }}</span>
            </button>
            <UiButton icon="settings" variant="ghost" size="sm" :label="t('inbox.views.rename', { name: v.name })" @click="startRename(v)" />
            <UiButton icon="trash" variant="ghost" size="sm" :label="t('inbox.views.delete', { name: v.name })" @click="emit('remove', v)" />
          </li>
        </ul>
        <form class="mt-3 flex items-end gap-2" @submit.prevent="submit">
          <UiInput
            ref="field"
            v-model="name"
            class="min-w-0 flex-1"
            dir="auto"
            :label="renaming ? t('inbox.views.renameLabel') : t('inbox.views.saveLabel')"
            :placeholder="t('inbox.views.placeholder')"
            :error="error || undefined"
            :hint="!renaming && full ? t('inbox.views.full') : undefined"
            :disabled="!renaming && full"
          />
          <UiButton type="submit" variant="secondary" :loading="busy" :disabled="!name.trim() || name.trim().length > 60 || (!renaming && full)" :class="error || (!renaming && full) ? 'mb-6' : ''">{{ t(renaming ? 'inbox.views.renameSave' : 'inbox.views.save') }}</UiButton>
        </form>
      </section>
    </div>
    <template #footer>
      <UiButton variant="ghost" :disabled="!narrowingCount(state)" @click="emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
      <UiButton @click="open = false">{{ t('inbox.views.done') }}</UiButton>
    </template>
  </UiSheet>
</template>
