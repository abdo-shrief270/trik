<script setup lang="ts">
import type { components } from '~/types/api'
import { roleLabel as roleName, type ApiRole } from '../../utils/team'

type Rules = components['schemas']['InboxRules']
type RulesUpdate = components['schemas']['InboxRulesUpdate']

/**
 * Settings › Team & hours: working hours and closures, the welcome and away messages, automatic assignment,
 * auto-away and response targets (GET/PATCH /team/rules), the teams, and the team panel. Owners and admins change
 * them (`workspace.teams.manage`); supervisors and read-only members read them (`workspace.teams.view`). The tab is
 * in the URL (?tab=).
 */
const { t, te, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const toast = useToast()
const { can, loaded: permsLoaded } = usePermissions()
const { enabled, loaded: featuresLoaded } = useFeatures()
useHead({ title: () => `${t('settingsNav.teamHours')} · ${t('brand.name')}` })

const canView = computed(() => can('workspace.teams.view'))
const canManage = computed(() => can('workspace.teams.manage'))
const canPanel = computed(() => can('workspace.members.view'))
const off = computed(() => featuresLoaded.value && !enabled('inbox'))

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

/** Saves one part of the rules; the answer (with `open_now`) replaces what is on screen. */
async function save(body: RulesUpdate): Promise<boolean> {
  try {
    const res = await call(useApi().PATCH('/team/rules', { params: inWorkspace(), body }))
    if (res.data) rules.value = res.data
    toast.success(t('teamHours.saved'))
    return true
  } catch (e) {
    toast.error(e instanceof ApiError && e.status === 422 ? t('teamHours.invalid') : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
    return false
  }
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

const TABS = ['hours', 'assignment', 'teams', 'panel'] as const
type Tab = (typeof TABS)[number]
const tabs = computed(() => TABS.filter((id) => id !== 'panel' || canPanel.value).map((id) => ({ id, label: t(`teamHours.tabs.${id}`) })))
const tab = computed<string>({
  get: () => (tabs.value.some((x) => x.id === route.query.tab) ? (route.query.tab as Tab) : 'hours'),
  set: (v) => void router.replace({ query: { ...route.query, tab: v === 'hours' ? undefined : v } }),
})

// "Open now / Closed": the API's answer, or what the hours editor shows while it has unsaved changes.
const openNow = ref<boolean | null>(null)
watch(rules, (r) => (openNow.value = r?.open_now ?? null))
</script>

<template>
  <SettingsFrame>
    <UiCard v-if="off"><UiEmptyState icon="info" :title="t('shell.featureOff.title')" :body="t('shell.featureOff.body')" /></UiCard>
    <UiCard v-else-if="permsLoaded && !canView"><UiEmptyState icon="eyeOff" :title="t('teamHours.denied.title')" :body="t('teamHours.denied.body')" /></UiCard>
    <template v-else>
      <header class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <!-- on a phone the frame's h1 already is this section's name: the h2 stays for screen readers only, the help moves beside the subtitle -->
          <h2 class="flex items-center gap-1 text-h2 font-bold max-md:sr-only">{{ t('teamHours.title') }}<UiHelp class="max-md:hidden" :title="t('help.teamHours.title')" :text="t('help.teamHours.body')" :href="helpUrl('team-and-hours', locale)" /></h2>
          <p class="text-body text-muted md:mt-1">{{ t('teamHours.sub') }}<UiHelp class="ms-1 align-middle md:hidden" :title="t('help.teamHours.title')" :text="t('help.teamHours.body')" :href="helpUrl('team-and-hours', locale)" /></p>
        </div>
        <span
          v-if="rules && openNow !== null"
          class="inline-flex min-h-8 items-center gap-2 rounded-chip px-3 text-sm font-semibold"
          :class="openNow ? 'bg-success-bg text-success' : 'bg-ink/[.06] text-muted'"
          data-open-chip
        >
          <span class="size-2 rounded-chip" :class="openNow ? 'bg-success' : 'bg-muted'" aria-hidden="true" />
          {{ t(!rules.hours.enabled && openNow ? 'teamHours.open.always' : openNow ? 'teamHours.open.open' : 'teamHours.open.closed') }}
        </span>
      </header>

      <UiTabs id="team-hours" v-model="tab" class="mt-5" :label="t('teamHours.tabs.label')" :tabs="tabs" />
      <div :id="tabPanelId('team-hours', tab)" role="tabpanel" :aria-labelledby="tabDomId('team-hours', tab)" class="mt-6">
        <template v-if="tab === 'hours' || tab === 'assignment'">
          <UiErrorState v-if="error" :message="t(problemMessageKey(error.problem))" :request-id="error.problem.requestId" :retrying="loading" @retry="load" />
          <div v-else-if="!rules" class="space-y-6" aria-busy="true"><UiSkeleton class="h-56 w-full !rounded-card" /><UiSkeleton class="h-40 w-full !rounded-card" /></div>
          <TeamHoursTab v-else-if="tab === 'hours'" :rules="rules" :can-manage="canManage" :save="save" @open="openNow = $event" />
          <TeamAssignmentTab v-else :rules="rules" :can-manage="canManage" :save="save" @panel="tab = 'panel'" />
        </template>
        <TeamsSection v-else-if="tab === 'teams'" :can-manage="canManage" :people="people" :workspace-strategy="rules?.assignment.strategy ?? 'off'" />
        <AgentsPanel v-else :can-manage="canManage" :role-label="roleLabel" :default-capacity="rules?.assignment.default_capacity ?? null" />
      </div>
    </template>
  </SettingsFrame>
</template>
