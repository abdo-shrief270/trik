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
  <UiEndPanelSection :title="t('inbox.assignments.title')" data-assignment>
    <template #end>
      <button type="button" class="relative inline-flex items-center gap-1 font-medium text-indigo hit-44 hover:underline" :aria-expanded="open" :aria-label="t(open ? 'inbox.assignments.hide' : 'inbox.assignments.show')" :title="t(open ? 'inbox.assignments.hide' : 'inbox.assignments.show')" data-assignment-toggle @click="toggle">
        <UiIcon name="history" :size="14" /><UiIcon :name="open ? 'chevronUp' : 'chevronDown'" :size="12" />
      </button>
    </template>
    <dl class="space-y-1">
      <div class="flex items-baseline justify-between gap-3">
        <dt class="text-muted">{{ t('inbox.assignments.assignee') }}</dt>
        <dd class="flex min-w-0 items-center gap-1.5">
          <bdi class="truncate font-medium">{{ person(assigneeId) ?? t('inbox.unassigned') }}</bdi>
          <UiChip v-if="assigneeId && source === 'auto'" tone="mute">{{ t('inbox.assignments.auto') }}</UiChip>
        </dd>
      </div>
      <div v-if="teams.length && !canMove" class="flex items-baseline justify-between gap-3">
        <dt class="text-muted">{{ t('inbox.team.label') }}</dt>
        <dd class="min-w-0 truncate font-medium" dir="auto">{{ teamName(teamId) ?? t('inbox.team.none') }}</dd>
      </div>
    </dl>
    <UiSelect
      v-if="teams.length && canMove"
      v-model="team"
      class="mt-2"
      :label="t('inbox.team.label')"
      :options="[{ value: 'none', label: t('inbox.team.none') }, ...teams.map((x) => ({ value: x.id, label: x.name }))]"
      :title="t('inbox.team.moveHint')"
      data-team-select
    />
    <div v-if="open" class="mt-2.5 border-t border-line-soft pt-2.5">
      <UiSkeleton v-if="loading && !events" class="h-16 w-full" />
      <p v-else-if="failed && !events" class="text-caption text-muted">{{ t('inbox.assignments.failed') }} <button type="button" class="relative font-medium text-indigo hit-44 hover:underline" @click="load()">{{ t('inbox.retry') }}</button></p>
      <p v-else-if="events && !events.length" class="text-caption text-muted">{{ t('inbox.assignments.empty') }}</p>
      <ol v-else-if="events" class="space-y-2.5">
        <li v-for="e in events" :key="e.id" class="flex gap-2 text-caption">
          <span class="mt-1.5 size-1.5 shrink-0 rounded-pill" :class="e.source === 'auto' ? 'bg-muted' : 'bg-indigo'" aria-hidden="true" />
          <div class="min-w-0">
            <p><bdi class="font-semibold">{{ actor(e) }}</bdi> · {{ line(e) }}</p>
            <p class="text-muted"><time :datetime="e.at">{{ formatDateTime(e.at, locale) }}</time><template v-if="e.reason"> · {{ t(`inbox.assignments.reason.${e.reason}`) }}</template></p>
          </div>
        </li>
      </ol>
      <UiButton v-if="events && next" variant="ghost" size="sm" class="mt-2" :loading="loading" @click="load(true)">{{ t('inbox.assignments.more') }}</UiButton>
    </div>
  </UiEndPanelSection>
</template>
