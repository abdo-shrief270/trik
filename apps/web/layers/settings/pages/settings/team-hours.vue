<script setup lang="ts">
import type { components } from '~/types/api'
import type TeamAssignmentTab from '../../components/TeamAssignmentTab.vue'
import type TeamHoursTab from '../../components/TeamHoursTab.vue'
import { roleLabel as roleName, type ApiRole } from '../../utils/team'

type Rules = components['schemas']['InboxRules']
type RulesUpdate = components['schemas']['InboxRulesUpdate']

/**
 * Settings › Team & hours: working hours and closures, the welcome and away messages, automatic assignment,
 * auto-away and response targets (GET/PATCH /team/rules), the teams, and the team panel. Owners and admins change
 * them (`workspace.teams.manage`); supervisors and read-only members read them (`workspace.teams.view`). S5: one page
 * with one save bar; the older ?tab= links lead to its sections.
 */
const { t, te, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const { can } = usePermissions()
useHead({ title: () => `${t('settingsNav.teamHours')} · ${t('brand.name')}` })

const canView = computed(() => can('workspace.teams.view'))
const canManage = computed(() => can('workspace.teams.manage'))
const canPanel = computed(() => can('workspace.members.view'))

const rules = ref<Rules | null>(null)
const loading = ref(true)
const error = ref<ApiError | null>(null)
async function load() {
  if (!canView.value) return
  loading.value = true
  error.value = null
  const workspace = session.workspaceId
  try {
    const data = (await call(useApi().GET('/team/rules', { params: inWorkspace() }))).data
    if (workspace === session.workspaceId) rules.value = data ?? null
  } catch (e) {
    error.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  } finally {
    loading.value = false
  }
}
watch([() => session.workspaceId, canView], () => {
  rules.value = null
  void load()
}, { immediate: true })

// Hours and messages, and assignment and targets: two parts of one form
const hoursForm = useTemplateRef<InstanceType<typeof TeamHoursTab>>('hoursForm')
const assignForm = useTemplateRef<InstanceType<typeof TeamAssignmentTab>>('assignForm')
const changes = computed(() => (hoursForm.value?.changes ?? 0) + (assignForm.value?.changes ?? 0))
const { busy, run } = useSettingsAction()
function discard() {
  hoursForm.value?.reset()
  assignForm.value?.reset()
}
async function save() {
  const h = hoursForm.value
  const a = assignForm.value
  if (!h || !a) return
  h.touch()
  if (!h.valid || !a.valid) {
    toast.error(t('teamHours.fix'))
    await nextTick()
    focusFirstInvalid()
    return
  }
  const body: RulesUpdate = { ...(h.changes ? h.body() : {}), ...(a.changes ? a.body() : {}) }
  await run('save', async () => {
    const res = await call(useApi().PATCH('/team/rules', { params: inWorkspace(), body }))
    if (res.data) rules.value = res.data
  }, t('teamHours.saved'), (e) => (e instanceof ApiError && e.status === 422 ? t('teamHours.invalid') : undefined))
}

// People (for team members and names) and role names (for the panel). Both need workspace.members.view.
const { data: people } = useAsyncData(
  () => `team-hours-people:${session.workspaceId}`,
  async () => {
    try {
      const res = await call(useApi().GET('/workspace/members', { params: inWorkspace() }))
      return (res.data ?? []).filter((m) => m.user_id).map((m) => ({ user_id: m.user_id as string, name: m.name ?? m.email ?? '' })).sort((a, b) => a.name.localeCompare(b.name))
    } catch {
      return []
    }
  },
  { watch: [() => session.workspaceId], default: () => [] },
)
const { data: roles } = useAsyncData(
  () => `team-hours-roles:${session.workspaceId}`,
  async () => {
    try {
      return ((await call(useApi().GET('/workspace/roles', { params: inWorkspace() }))).data ?? []) as ApiRole[]
    } catch {
      return [] as ApiRole[]
    }
  },
  { watch: [() => session.workspaceId], default: () => [] as ApiRole[] },
)
const ownWord = (role: string) => (te(`roles.${role}`) ? t(`roles.${role}`) : null)
function roleLabel(role: string | null | undefined): string {
  if (!role) return ''
  const known = roles.value.find((r) => r.id === role)
  return known ? roleName(known, locale.value, ownWord) : (ownWord(role) ?? role)
}

const counts = ref<{ online: number; all: number } | null>(null)
const { teams } = useTeams()
const sections = computed(() => [
  { id: 'teams', label: t('teamHours.tabs.teams'), count: teams.value.length },
  ...(canPanel.value ? [{ id: 'panel', label: t('teamHours.tabs.panel'), count: counts.value?.all }] : []),
  { id: 'assignment', label: t('teamHours.tabs.assignment') },
  { id: 'hours', label: t('teamHours.tabs.hours') },
])

// "Open now / Closed": the API's answer, or what the hours editor shows while it has unsaved changes.
const openNow = ref<boolean | null>(null)
watch(rules, (r) => (openNow.value = r?.open_now ?? null))
// what a customer gets out of hours, as it is being written
const awayText = computed(() => {
  const m = hoursForm.value?.away
  return m?.enabled ? (locale.value === 'ar' ? m.ar || m.en : m.en || m.ar).trim() : ''
})
</script>

<template>
  <SettingsFrame :subtitle="t('teamHours.sub')" feature="inbox" permission="workspace.teams.view" :dirty="canManage && rules ? changes : undefined" :saving="busy === 'save'" @save="save" @discard="discard">
    <template #tabs><SettingsJump :label="t('teamHours.tabs.label')" :sections="sections" /></template>
    <UiAlert v-if="rules && !canManage" tone="info">{{ t('teamHours.readOnly') }}</UiAlert>
    <TeamsSection :can-manage="canManage" :people="people" :workspace-strategy="rules?.assignment.strategy ?? 'off'" />
    <AgentsPanel v-if="canPanel" :can-manage="canManage" :role-label="roleLabel" :default-capacity="rules?.assignment.default_capacity ?? null" @counts="(online, all) => (counts = { online, all })" />
    <UiErrorState v-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" @retry="load" />
    <div v-else-if="!rules" class="flex flex-col gap-4" aria-busy="true"><UiSkeleton class="h-56 w-full !rounded-card" /><UiSkeleton class="h-40 w-full !rounded-card" /></div>
    <template v-else>
      <TeamAssignmentTab ref="assignForm" :rules="rules" :can-manage="canManage" />
      <TeamHoursTab ref="hoursForm" :rules="rules" :can-manage="canManage" @open="openNow = $event" />
    </template>

    <template #aside>
      <SettingsCard v-if="rules && openNow !== null" :title="t('settingsUi.teamHours.now')" padded>
        <p class="mb-2.5"><UiChip :tone="openNow ? 'ok' : 'mute'" data-open-chip>{{ t(!rules.hours.enabled && openNow ? 'teamHours.open.always' : openNow ? 'teamHours.open.open' : 'teamHours.open.closed') }}</UiChip></p>
        <SettingsFacts v-if="counts" :facts="[{ label: t('agentStatus.online'), value: t('settingsUi.team.of', { n: formatNumber(counts.online, locale), all: formatNumber(counts.all, locale) }) }]" />
      </SettingsCard>
      <SettingsCard v-if="awayText" :title="t('settingsUi.teamHours.customers')" :description="t('settingsUi.teamHours.customersHint')" padded>
        <div class="rounded-card bg-surface-sunken p-3"><p class="rounded-card bg-surface px-3 py-2 text-caption break-words whitespace-pre-line shadow-1" dir="auto">{{ awayText }}</p></div>
      </SettingsCard>
      <SettingsNotes :title="t('settingsUi.howItWorks')" :items="[1, 2, 3].map((n) => t(`settingsUi.teamHours.note${n}`))" :href="helpUrl('team-and-hours', locale)" />
    </template>
  </SettingsFrame>
</template>
