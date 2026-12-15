<script setup lang="ts">
import type { components } from '~/types/api'
import type { Team } from '~/composables/useTeams'

type AssignmentEvent = components['schemas']['AssignmentEvent']

/**
 * Who this conversation belongs to and how it got there (#58, #84): the assignee, the team (a person who may assign
 * can move it to another team's queue), and the timeline of every change, by a person or by the automatic
 * assignment, with its reason. The timeline loads when it is opened.
 */
const props = defineProps<{
  conversationId: string
  assigneeId?: string | null
  teamId?: string | null
  /** Who chose the assignee: a person or the automatic assignment. */
  source?: 'person' | 'auto' | null
  teams: Team[]
  canMove: boolean
  nameOf: (id?: string | null) => string | null
  /** Changes when the conversation does (assignee, team): the open timeline reloads. */
  stamp?: string
}>()
const emit = defineEmits<{ team: [string | null] }>()
const { t, locale } = useI18n()

const team = computed({
  get: () => props.teamId ?? 'none',
  set: (v: string) => v !== (props.teamId ?? 'none') && emit('team', v === 'none' ? null : v),
})
const teamName = (id?: string | null) => (id ? props.teams.find((x) => x.id === id)?.name ?? t('inbox.team.unknown') : null)
const person = (id?: string | null) => (id ? props.nameOf(id) ?? t('inbox.teammate') : null)

const open = ref(false)
const events = ref<AssignmentEvent[] | null>(null)
const next = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
async function load(more = false) {
  if (loading.value) return
  loading.value = true
  failed.value = false
  const id = props.conversationId
  try {
    const res = await call(useApi().GET('/inbox/conversations/{conversation}/assignments', { params: { ...inWorkspace(), path: { conversation: id }, query: { per_page: 20, ...(more && next.value ? { cursor: next.value } : {}) } } }))
    if (id !== props.conversationId) return
    events.value = more ? [...(events.value ?? []), ...(res.data ?? [])] : res.data ?? []
    next.value = res.meta?.next_cursor ?? null
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
function toggle() {
  open.value = !open.value
  if (open.value && !events.value) void load()
}
watch(() => props.conversationId, () => {
  open.value = false
  events.value = null
  next.value = null
})
watch(() => [props.assigneeId, props.teamId, props.stamp], () => open.value && void load())

/** One change as a sentence: who did it (or "Automatic"), and what changed. */
function line(e: AssignmentEvent): string {
  const teamMoved = (e.team_id ?? null) !== (e.previous_team_id ?? null)
  const personMoved = (e.assignee_id ?? null) !== (e.previous_assignee_id ?? null)
  const parts: string[] = []
  if (personMoved || !teamMoved) parts.push(e.assignee_id ? t('inbox.assignments.toPerson', { name: person(e.assignee_id) }) : t('inbox.assignments.unassigned'))
  if (teamMoved) parts.push(e.team_id ? t('inbox.assignments.toTeam', { name: teamName(e.team_id) }) : t('inbox.assignments.noTeam'))
  return parts.join(locale.value === 'ar' ? '، ' : ', ')
}
const actor = (e: AssignmentEvent) => (e.source === 'auto' ? t('inbox.assignments.auto') : person(e.actor_id) ?? t('inbox.teammate'))
</script>

<template>
  <section class="border-b border-line p-4 md:p-5" :aria-label="t('inbox.assignments.title')" data-assignment>
    <h3 class="text-sm font-semibold text-muted">{{ t('inbox.assignments.title') }}</h3>
    <dl class="mt-3 space-y-2 text-body">
      <div class="flex items-baseline justify-between gap-3">
        <dt class="text-muted">{{ t('inbox.assignments.assignee') }}</dt>
        <dd class="min-w-0 text-end">
          <span class="font-medium">{{ person(assigneeId) ?? t('inbox.unassigned') }}</span>
          <span v-if="assigneeId && source === 'auto'" class="ms-1.5 rounded-md bg-ink/[.06] px-1.5 py-0.5 text-xs text-muted">{{ t('inbox.assignments.auto') }}</span>
        </dd>
      </div>
      <div v-if="teams.length && !canMove" class="flex items-baseline justify-between gap-3">
        <dt class="text-muted">{{ t('inbox.team.label') }}</dt>
        <dd class="min-w-0 truncate text-end font-medium" dir="auto">{{ teamName(teamId) ?? t('inbox.team.none') }}</dd>
      </div>
    </dl>
    <UiSelect
      v-if="teams.length && canMove"
      v-model="team"
      class="mt-3"
      :label="t('inbox.team.move')"
      :hint="t('inbox.team.moveHint')"
      :options="[{ value: 'none', label: t('inbox.team.none') }, ...teams.map((x) => ({ value: x.id, label: x.name }))]"
      data-team-select
    />

    <button type="button" class="mt-3 inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-indigo hover:underline" :aria-expanded="open" data-assignment-toggle @click="toggle">
      <UiIcon name="clock" :size="16" />{{ t(open ? 'inbox.assignments.hide' : 'inbox.assignments.show') }}
    </button>
    <div v-if="open" class="mt-1">
      <UiSkeleton v-if="loading && !events" class="h-16 w-full" />
      <p v-else-if="failed && !events" class="text-sm text-muted">{{ t('inbox.assignments.failed') }} <button type="button" class="font-semibold text-indigo underline" @click="load()">{{ t('inbox.retry') }}</button></p>
      <p v-else-if="events && !events.length" class="text-sm text-muted">{{ t('inbox.assignments.empty') }}</p>
      <ol v-else-if="events" class="space-y-3 border-s border-line ps-4">
        <li v-for="e in events" :key="e.id" class="relative text-sm">
          <span class="absolute -start-[1.3rem] top-1.5 size-2 rounded-chip" :class="e.source === 'auto' ? 'bg-muted' : 'bg-indigo'" aria-hidden="true" />
          <p><span class="font-semibold">{{ actor(e) }}</span> · {{ line(e) }}</p>
          <p class="text-xs text-muted">
            <time :datetime="e.at">{{ formatDateTime(e.at, locale) }}</time>
            <template v-if="e.reason"> · {{ t(`inbox.assignments.reason.${e.reason}`) }}</template>
          </p>
        </li>
      </ol>
      <UiButton v-if="events && next" variant="ghost" size="sm" class="mt-2" :loading="loading" @click="load(true)">{{ t('inbox.assignments.more') }}</UiButton>
    </div>
  </section>
</template>
