<script setup lang="ts">
import type { components } from '~/types/api'
import type { SettingsColumn } from '../utils/phoneTable'
import { AGENT_DOT, AGENT_STATUSES, type AgentStatus } from '~/utils/agentStatus'
import { applyAgentEvent, loadOf, sortAgents, toWeek, weekEmpty, weekValid, cleanWeek, wholeNumber, type WeekHours } from '../utils/teamHours'

type Agent = components['schemas']['Agent']

/**
 * Settings › Team & hours › Team now (#86): everyone who answers conversations, with their status, how many open
 * conversations they hold against their capacity, whether they are on shift, and their teams. It follows status
 * changes live. Owners and admins set a person's capacity, their own hours (a shift) or their status.
 */
const props = defineProps<{ canManage: boolean; roleLabel: (role: string | null | undefined) => string; /** The workspace's default capacity (null: no limit), for the edit form's hint. */ defaultCapacity?: number | null }>()
const { t, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const { teams } = useTeams()

const agents = ref<Agent[]>([])
const loading = ref(true)
const error = ref<ApiError | null>(null)
async function load() {
  const workspace = session.workspaceId
  try {
    const data = (await call(useApi().GET('/team/agents', { params: inWorkspace() }))).data ?? []
    if (workspace !== session.workspaceId) return
    agents.value = data
    error.value = null
  } catch (e) {
    if (!agents.value.length) error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    loading.value = false
  }
}
watch(() => session.workspaceId, () => {
  agents.value = []
  loading.value = true
  void load()
}, { immediate: true })
const soon = settle(load, 600)
onRealtime((e) => {
  if (e.type === 'agent.status_changed') {
    // the event carries the status and the load (#553): no refetch, unless it is someone the list doesn't have yet
    if (agents.value.some((x) => x.user_id === e.user_id)) agents.value = agents.value.map((x) => (x.user_id === e.user_id ? applyAgentEvent(x, e) : x))
    else soon()
  }
  if (e.type === 'conversation.updated' || e.type === 'resync') soon()
})
let timer: ReturnType<typeof setInterval> | undefined
onMounted(() => (timer = setInterval(() => document.visibilityState === 'visible' && !realtimeConnected.value && void load(), 60_000)))
onBeforeUnmount(() => clearInterval(timer))

const rows = computed(() => sortAgents(agents.value).map((a) => ({ ...a, id: a.user_id, limit: limitOf(a), load: loadOf(a.open_conversations, limitOf(a)) })))
/** The capacity that applies: their own, else the workspace's default (`effective_capacity`); null: no limit. */
const limitOf = (a: Agent) => (a.effective_capacity !== undefined ? a.effective_capacity : a.capacity) ?? null
const counts = computed(() => Object.fromEntries(AGENT_STATUSES.map((s) => [s, agents.value.filter((a) => a.status === s).length])) as Record<AgentStatus, number>)
const emit = defineEmits<{ counts: [online: number, all: number] }>()
watch([counts, agents], () => emit('counts', counts.value.online, agents.value.length))
const nameOf = (a: Agent) => (a.user_id === session.user?.id ? t('teamHours.panel.you', { name: a.name ?? '' }) : a.name ?? t('inbox.teammate'))
const teamNames = (a: Agent) => a.team_ids.map((id) => teams.value.find((x) => x.id === id)?.name).filter((n): n is string => !!n)
const num = (n: number) => formatNumber(n, locale.value)
const columns = computed<SettingsColumn[]>(() => [
  { id: 'name', label: t('teamHours.panel.col.agent'), primary: true },
  { id: 'status', phone: 'chip', label: t('teamHours.panel.col.status') },
  { id: 'load', phone: 'block', label: t('teamHours.panel.col.load') },
  { id: 'shift', phone: 'foot', label: t('teamHours.panel.col.shift') },
  { id: 'teams', phone: 'foot', label: t('teamHours.panel.col.teams') },
  ...(props.canManage ? [{ id: 'actions', label: t('teamHours.panel.col.actions'), hideLabel: true, align: 'end' as const }] : []),
])

// Edit one person: status, capacity, their own hours.
const open = ref(false)
const editing = ref<Agent | null>(null)
const status = ref<string>('offline')
const capacity = ref('')
const ownShift = ref(false)
const shift = ref<WeekHours>(toWeek(null))
const saving = ref(false)
const tried = ref(false)
function start(a: Agent) {
  editing.value = a
  status.value = a.status
  capacity.value = a.capacity ? String(a.capacity) : ''
  ownShift.value = !!a.shift
  shift.value = toWeek(a.shift)
  tried.value = false
  open.value = true
}
const capacityValue = computed(() => wholeNumber(capacity.value, 1, 1000))
const shiftBad = computed(() => ownShift.value && (!weekValid(shift.value) || weekEmpty(shift.value)))
async function save() {
  tried.value = true
  const a = editing.value
  if (!a || saving.value || capacityValue.value === 'invalid' || shiftBad.value) return
  saving.value = true
  try {
    const hours = ownShift.value ? cleanWeek(shift.value) : null
    const body = {
      ...(status.value !== a.status ? { status: status.value as AgentStatus } : {}),
      ...(capacityValue.value !== (a.capacity ?? null) ? { capacity: capacityValue.value } : {}),
      ...(sameValue(hours, a.shift ? cleanWeek(toWeek(a.shift)) : null) ? {} : { shift: hours }),
    }
    if (!Object.keys(body).length) { open.value = false; return }
    const res = await call(useApi().PATCH('/team/agents/{user}', { params: { ...inWorkspace(), path: { user: a.user_id } }, body }))
    if (res.data) agents.value = agents.value.map((x) => (x.user_id === a.user_id ? res.data : x))
    open.value = false
    toast.success(t('teamHours.panel.saved'))
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsCard id="panel" :title="t('teamHours.panel.title')" :description="t('teamHours.panel.sub')">
    <template #actions><UiButton size="sm" variant="secondary" :loading="loading" @click="loading = true; load()"><UiIcon name="refresh" :size="14" />{{ t('settingsUi.refresh') }}</UiButton></template>

    <UiErrorState v-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" @retry="load" />
    <template v-else>
        <SettingsTable :columns="columns" :rows="rows" :caption="t('teamHours.panel.title')" :loading="loading" :row-label="(a) => a.name ?? ''">
          <template #cell-name="{ row: a }">
            <span class="flex min-w-0 items-center gap-3">
              <UiAvatar :id="a.user_id" :name="a.name ?? '?'" size="sm" />
              <span class="min-w-0">
                <span class="block truncate font-semibold" dir="auto">{{ nameOf(a) }}</span>
                <span class="block truncate text-caption text-muted">{{ roleLabel(a.role) }}</span>
              </span>
            </span>
          </template>
          <template #cell-status="{ row: a }">
            <span class="inline-flex items-center gap-2 whitespace-nowrap" :data-status="a.status">
              <span class="size-2 shrink-0 rounded-pill" :class="AGENT_DOT[a.status]" aria-hidden="true" />{{ t(`agentStatus.${a.status}`) }}
            </span>
            <span v-if="a.status !== 'online' && a.status_source === 'auto'" class="block text-caption text-muted">{{ t('teamHours.panel.auto') }}</span>
            <span v-else-if="a.status !== 'online' && a.last_seen_at" class="block text-caption text-muted">{{ t('teamHours.panel.seen', { when: relativeTime(a.last_seen_at, locale) }) }}</span>
          </template>
          <template #phone-load="{ row: a }"><span :class="a.load.full ? 'font-medium text-warning' : ''">{{ a.limit ? t('settingsUi.team.of', { n: num(a.open_conversations), all: num(a.limit) }) : num(a.open_conversations) }}</span> {{ a.load.full ? t('teamHours.panel.full') : !a.limit ? t('teamHours.panel.noLimit') : a.capacity ? t('teamHours.panel.open') : t('teamHours.panel.openDefault') }}</template>
          <template #cell-load="{ row: a }">
            <span class="whitespace-nowrap tabular-nums" :class="a.load.full ? 'font-semibold text-warning' : ''">
              {{ a.limit ? t('settingsUi.team.of', { n: num(a.open_conversations), all: num(a.limit) }) : num(a.open_conversations) }}
            </span>
            <span v-if="a.load.ratio !== null" class="mt-1 block h-1.5 w-24 overflow-hidden rounded-chip bg-line" aria-hidden="true"><span class="block h-full rounded-chip" :class="a.load.full ? 'bg-warning' : 'bg-indigo'" :style="{ width: `${Math.round(a.load.ratio * 100)}%` }" /></span>
            <span class="block text-caption text-muted">{{ a.load.full ? t('teamHours.panel.full') : !a.limit ? t('teamHours.panel.noLimit') : a.capacity ? t('teamHours.panel.open') : t('teamHours.panel.openDefault') }}</span>
          </template>
          <template #cell-shift="{ row: a }">
            <UiChip :tone="a.on_shift ? 'ok' : 'mute'">{{ t(a.on_shift ? 'teamHours.panel.onShift' : 'teamHours.panel.offShift') }}</UiChip>
            <span class="mt-0.5 block text-caption text-muted">{{ t(a.shift ? 'teamHours.panel.ownHours' : 'teamHours.panel.workspaceHours') }}</span>
          </template>
          <template #cell-teams="{ row: a }">
            <span v-if="teamNames(a).length" class="flex flex-wrap gap-1">
              <span v-for="n in teamNames(a)" :key="n" class="max-w-32 truncate rounded-md bg-ink/[.06] px-1.5 py-0.5 text-xs text-muted" dir="auto">{{ n }}</span>
            </span>
            <span v-else class="text-muted">—</span>
          </template>
          <template #cell-actions="{ row: a }">
            <UiButton variant="secondary" size="sm" :aria-label="t('teamHours.panel.editOne', { name: a.name ?? '' })" data-edit-agent @click="start(a)">{{ t('teamHours.panel.edit') }}</UiButton>
          </template>
          <template #empty>
            <UiEmptyState icon="user" :title="t('teamHours.panel.emptyTitle')" :body="t('teamHours.panel.emptyBody')">
              <UiButton to="/settings/team" variant="secondary" size="sm">{{ t('teamHours.panel.invite') }}</UiButton>
            </UiEmptyState>
          </template>
        </SettingsTable>
      <p class="px-4 py-2.5 text-caption text-muted">
        <span v-if="agents.length" data-agent-counts><template v-for="s in AGENT_STATUSES" :key="s">{{ num(counts[s]) }} {{ t(`agentStatus.${s}`) }} · </template></span>{{ t('teamHours.panel.note') }}
      </p>
    </template>

    <UiModal v-model="open" size="lg" :title="t('teamHours.panel.editTitle', { name: `\u2068${editing?.name ?? ''}\u2069` })" :dismissible="!saving">
      <form id="agent-form" class="space-y-5" novalidate @submit.prevent="save">
        <div class="grid gap-4 sm:grid-cols-2">
          <UiSelect v-model="status" :label="t('teamHours.panel.col.status')" :hint="t('teamHours.panel.statusHint')" :options="AGENT_STATUSES.map((s) => ({ value: s, label: t(`agentStatus.${s}`) }))" />
          <UiInput v-model="capacity" inputmode="numeric" dir="ltr" :label="t('teamHours.panel.capacity')" :hint="defaultCapacity ? t('teamHours.panel.capacityHintDefault', { n: num(defaultCapacity) }) : t('teamHours.panel.capacityHint')" :placeholder="defaultCapacity ? num(defaultCapacity) : t('teamHours.panel.noLimit')" :error="capacityValue === 'invalid' ? t('teamHours.panel.capacityError') : undefined" />
        </div>
        <UiSwitch v-model="ownShift" :label="t('teamHours.panel.ownShift')" :description="t('teamHours.panel.ownShiftHint')" />
        <template v-if="ownShift">
          <HoursEditor v-model="shift" />
          <p v-if="tried && shiftBad" class="text-sm text-danger" role="alert">{{ t(weekEmpty(shift) ? 'teamHours.panel.shiftEmpty' : 'teamHours.fix') }}</p>
        </template>
      </form>
      <template #footer>
        <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="agent-form" :loading="saving">{{ t('teamHours.save') }}</UiButton>
      </template>
    </UiModal>
  </SettingsCard>
</template>
