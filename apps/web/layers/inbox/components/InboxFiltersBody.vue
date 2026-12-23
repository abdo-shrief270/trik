<script setup lang="ts">
import type { InboxTag, InboxView } from '../composables/useInboxTools'
import type { Team } from '~/composables/useTeams'
import type { components } from '~/types/api'
import { isOrderFilter } from '../utils/orders'
import { INBOX_CHANNELS, PRIORITIES, type InboxChannel, type InboxQueue, type InboxViewState, type Priority } from '../utils/tools'

/**
 * What is inside "Filters and views" (W18 on a desktop, X2 on a phone): unread only, past the response target, the
 * customer's order, the sort,
 * and, where the side panel is folded away, the status, channel and teammate; then priority, tag, team, WhatsApp
 * number and the person's saved views (apply, rename, delete, save the current filters as a new one).
 */
const props = defineProps<{
  state: InboxViewState
  tags: InboxTag[]
  /** The workspace's teams (empty: no teams, or this person can't see them: the team filter hides). */
  teams?: Team[]
  /** The connected WhatsApp numbers, when there is more than one (#267): the number filter shows. */
  numbers?: components['schemas']['WhatsAppNumber'][]
  /** The other channels turned on here (Instagram, Messenger, the website chat). */
  channels?: InboxChannel[]
  /** Teammates to filter by (empty: this person can't see the team). */
  people?: { id: string; name: string }[]
  /** The order filters this person may use, with their counts (empty: they can't see orders). */
  orders?: { id: string; label: string; count?: number }[]
  views: InboxView[]
  /** The saved view the current filters match, if any. */
  activeView: string | null
  saveView: (name: string) => Promise<string | null>
  renameView: (id: string, name: string) => Promise<string | null>
  /** The side panel is a column (from 1200 px): status, channel and teammate are there, not here. */
  wide?: boolean
}>()
const emit = defineEmits<{ change: [Partial<InboxViewState>]; apply: [InboxView]; remove: [InboxView] }>()
const { t } = useI18n()
const session = useSessionStore()

const one = (v: string | string[] | undefined) => (typeof v === 'string' && v !== 'any' ? v : null)
const priority = computed({
  get: () => props.state.priority as string[],
  set: (v: string | string[] | undefined) => emit('change', { priority: PRIORITIES.filter((p) => Array.isArray(v) && v.includes(p)) as Priority[] }),
})
const tag = computed({ get: () => props.state.tag ?? 'any', set: (v: string | string[] | undefined) => emit('change', { tag: one(v) }) })
const unread = computed({ get: () => props.state.unread, set: (v: boolean) => emit('change', { unread: v }) })
const overdue = computed({ get: () => !!props.state.overdue, set: (v: boolean) => emit('change', { overdue: v }) })
const team = computed({ get: () => props.state.team ?? 'any', set: (v: string | string[] | undefined) => emit('change', { team: one(v) }) })
const number = computed({ get: () => props.state.number ?? 'any', set: (v: string | string[] | undefined) => emit('change', { number: one(v) }) })
const order = computed({ get: () => props.state.order ?? 'all', set: (v: string | string[] | undefined) => emit('change', { order: isOrderFilter(v) ? v : null }) })
const sort = computed({ get: () => props.state.sort ?? 'newest', set: (v: string) => emit('change', { sort: v === 'oldest_waiting' ? v : null }) })
const numberName = (n: components['schemas']['WhatsAppNumber']) => n.label?.trim() || n.display_phone_number || n.external_id || ''

// Folded side panel: the status (open, snoozed, closed), the channel and whose conversations.
const status = computed({
  get: () => (props.state.queue === 'snoozed' || props.state.queue === 'closed' ? props.state.queue : 'open'),
  set: (v: string) => emit('change', { queue: (v === 'open' ? (['mine', 'unassigned', 'mentions'].includes(props.state.queue) ? props.state.queue : 'open') : v) as InboxQueue }),
})
const channel = computed({
  get: () => (props.state.channel?.length === 1 ? props.state.channel[0]! : 'any'),
  set: (v: string | string[] | undefined) => emit('change', { channel: one(v) ? [one(v) as InboxChannel] : [] }),
})
const channelChips = computed(() => [{ id: 'any', label: t('inbox.channel.all') }, ...INBOX_CHANNELS.filter((c) => c === 'whatsapp' || props.channels?.includes(c)).map((c) => ({ id: c, label: t(`inbox.channel.${c}`) }))])
const who = computed({
  get: () => (props.state.queue === 'mine' ? 'me' : props.state.queue === 'unassigned' ? 'none' : props.state.assignee ?? 'any'),
  set: (v: string | string[] | undefined) => {
    const id = one(v)
    if (id === 'me') emit('change', { queue: 'mine', assignee: null })
    else if (id === 'none') emit('change', { queue: 'unassigned', assignee: null })
    else emit('change', { queue: props.state.queue === 'mine' || props.state.queue === 'unassigned' ? 'open' : props.state.queue, assignee: id })
  },
})
const whoChips = computed(() => [
  { id: 'any', label: t('inbox.narrow.anyone') },
  { id: 'me', label: t('inbox.narrow.me') },
  ...(props.people ?? []).filter((p) => p.id !== session.user?.id).map((p) => ({ id: p.id, label: p.name })),
  { id: 'none', label: t('inbox.narrow.nobody') },
])

// Save the current filters under a name, or rename a view: one small form for both.
const name = ref('')
const renaming = ref<string | null>(null)
const busy = ref(false)
const error = ref('')
const field = ref<{ focus: () => void } | null>(null)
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
  <div class="space-y-4">
    <UiSwitch v-model="unread" :label="t('inbox.unreadOnlyLong')" />
    <UiSwitch v-model="overdue" :label="t('inbox.due.filterLong')" :description="t('inbox.due.filterHint')" data-filter="overdue" />

    <template v-if="!wide">
      <section>
        <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.narrow.status') }}</h3>
        <UiSegmented v-model="status" block size="sm" :label="t('inbox.narrow.status')" :options="[{ value: 'open', label: t('inbox.filters.open') }, { value: 'snoozed', label: t('inbox.filters.snoozed') }, { value: 'closed', label: t('inbox.filters.closed') }]" />
      </section>
      <section v-if="channelChips.length > 2" data-filter="channel">
        <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.narrow.channel') }}</h3>
        <UiFilterChips v-model="channel" wrap :label="t('inbox.narrow.channel')" :chips="channelChips" />
      </section>
      <section data-filter="assignee">
        <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.narrow.assignee') }}</h3>
        <UiFilterChips v-model="who" wrap :label="t('inbox.narrow.assignee')" :chips="whoChips" />
      </section>
    </template>

    <section v-if="orders?.length" data-filter="order">
      <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.byOrder.label') }}</h3>
      <UiFilterChips v-model="order" wrap :label="t('inbox.byOrder.filter')" :chips="[{ id: 'all', label: t('inbox.byOrder.all') }, ...orders]" />
    </section>
    <section data-filter="sort">
      <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.sort.label') }}</h3>
      <UiSegmented v-model="sort" block size="sm" :label="t('inbox.sort.label')" :options="[{ value: 'newest', label: t('inbox.sort.newest') }, { value: 'oldest_waiting', label: t('inbox.sort.oldest_waiting') }]" />
      <p class="mt-1 text-caption text-muted">{{ t('inbox.sort.hint') }}</p>
    </section>

    <section>
      <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.priority.label') }}</h3>
      <UiFilterChips v-model="priority" multiple wrap :label="t('inbox.priority.filter')" :chips="PRIORITIES.map((p) => ({ id: p, label: t(`inbox.priority.${p}`) }))" />
    </section>

    <section>
      <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.tags.label') }}</h3>
      <UiFilterChips v-if="tags.length" v-model="tag" wrap :label="t('inbox.tags.filter')" :chips="[{ id: 'any', label: t('inbox.tags.any') }, ...tags.map((x) => ({ id: x.id, label: x.name }))]" />
      <p v-else class="text-caption text-muted">{{ t('inbox.tags.empty') }}</p>
    </section>

    <section v-if="teams?.length" data-filter="team">
      <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.team.label') }}</h3>
      <UiFilterChips v-model="team" wrap :label="t('inbox.team.filter')" :chips="[{ id: 'any', label: t('inbox.team.any') }, ...teams.map((x) => ({ id: x.id, label: x.name })), { id: 'none', label: t('inbox.team.none') }]" />
    </section>

    <section v-if="numbers?.length" data-filter="number">
      <h3 class="mb-1.5 text-caption font-medium text-muted">{{ t('inbox.number.label') }}</h3>
      <UiFilterChips v-model="number" wrap :label="t('inbox.number.filter')" :chips="[{ id: 'any', label: t('inbox.number.any') }, ...numbers.map((x) => ({ id: x.id ?? '', label: x.test ? `${numberName(x)} (${t('whatsapp.list.test')})` : numberName(x) }))]" />
    </section>

    <section class="border-t border-line pt-3">
      <h3 class="mb-1 flex items-center gap-1 text-caption font-medium text-muted">
        {{ t('inbox.views.saved') }}<span v-if="views.length" dir="ltr">· {{ t('inbox.views.count', { n: views.length, max: 20 }) }}</span>
        <UiHelp :title="t('help.views.title')" :text="t('help.views.body')" />
      </h3>
      <p v-if="!views.length" class="text-caption text-muted">{{ t('inbox.views.none') }}</p>
      <ul v-else>
        <li v-for="v in views" :key="v.id" class="flex items-center gap-0.5">
          <button type="button" class="flex min-h-9 min-w-0 flex-1 items-center gap-2 rounded-control px-1.5 text-start hover:bg-surface-hover max-md:min-h-11" :aria-pressed="activeView === v.id" data-view @click="emit('apply', v)">
            <span class="truncate" :class="activeView === v.id ? 'font-semibold text-indigo' : ''" dir="auto">{{ v.name }}</span>
          </button>
          <UiButton icon="edit" variant="ghost" size="sm" :label="t('inbox.views.rename', { name: v.name })" @click="startRename(v)" />
          <UiButton icon="trash" variant="ghost" size="sm" :label="t('inbox.views.delete', { name: v.name })" @click="emit('remove', v)" />
        </li>
      </ul>
      <form class="mt-2 flex items-start gap-2" @submit.prevent="submit">
        <UiInput
          ref="field"
          v-model="name"
          class="min-w-0 flex-1"
          dir="auto"
          hide-label
          :label="renaming ? t('inbox.views.renameLabel') : t('inbox.views.saveLabel')"
          :placeholder="renaming ? t('inbox.views.renameLabel') : t('inbox.views.saveLabel')"
          :error="error || undefined"
          :hint="!renaming && full ? t('inbox.views.full') : undefined"
          :disabled="!renaming && full"
        />
        <UiButton type="submit" variant="secondary" :loading="busy" :disabled="!name.trim() || name.trim().length > 60 || (!renaming && full)">{{ t(renaming ? 'inbox.views.renameSave' : 'inbox.views.save') }}</UiButton>
      </form>
    </section>
  </div>
</template>
