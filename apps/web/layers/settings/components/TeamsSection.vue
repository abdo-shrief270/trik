<script setup lang="ts">
import type { Team } from '~/composables/useTeams'

interface Person { user_id: string; name: string }
type Strategy = 'off' | 'round_robin' | 'least_busy'

/**
 * Settings › Team & hours › Teams (#84): departments such as Sales or Support. A conversation moved to a team waits
 * in that team's queue and is assigned among its members. Owners and admins add, rename and delete teams and choose
 * their members; everyone else who can open this page reads the list.
 */
const props = defineProps<{ canManage: boolean; people: Person[]; workspaceStrategy: Strategy }>()
const { t, locale } = useI18n()
const toast = useToast()
const confirm = useConfirm()
const { teams, loaded, reload } = useTeams()
onMounted(reload)

const nameOf = (id: string) => props.people.find((p) => p.user_id === id)?.name ?? null
const membersOf = (team: Team) => team.member_ids.map((id) => ({ id, name: nameOf(id) })).filter((m): m is { id: string; name: string } => !!m.name)
const strategyLabel = (team: Team) => (team.assignment_strategy ? t(`teamHours.assignment.${team.assignment_strategy}.label`) : t('teamHours.teams.sameAsWorkspace', { rule: t(`teamHours.assignment.${props.workspaceStrategy}.label`) }))

const open = ref(false)
const editing = ref<Team | null>(null)
const name = ref('')
const members = ref<string[]>([])
const strategy = ref<string>('workspace')
const error = ref('')
const saving = ref(false)
function start(team: Team | null) {
  editing.value = team
  name.value = team?.name ?? ''
  members.value = [...(team?.member_ids ?? [])]
  strategy.value = team?.assignment_strategy ?? 'workspace'
  error.value = ''
  open.value = true
}
function toggle(id: string) {
  members.value = members.value.includes(id) ? members.value.filter((x) => x !== id) : [...members.value, id]
}
async function save() {
  const value = name.value.trim()
  error.value = !value ? t('teamHours.teams.errors.name') : [...value].length > 80 ? t('teamHours.teams.errors.long') : ''
  if (error.value || saving.value) return
  saving.value = true
  try {
    const body = { name: value, member_ids: members.value, assignment_strategy: strategy.value === 'workspace' ? null : (strategy.value as Strategy) }
    if (editing.value) await call(useApi().PATCH('/team/teams/{team}', { params: { ...inWorkspace(), path: { team: editing.value.id } }, body }))
    else await call(useApi().POST('/team/teams', { params: inWorkspace(), body }))
    open.value = false
    toast.success(t('teamHours.teams.saved'))
    void reload()
  } catch (e) {
    if (e instanceof ApiError && e.code === 'too-many-teams') error.value = t('teamHours.teams.errors.tooMany')
    else if (e instanceof ApiError && e.status === 422) error.value = t(e.field('name') ? 'teamHours.teams.errors.exists' : 'teamHours.teams.errors.invalid')
    else error.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
async function remove(team: Team) {
  if (!(await confirm({ title: t('teamHours.teams.deleteTitle', { name: team.name }), body: t('teamHours.teams.deleteBody'), confirmLabel: t('teamHours.teams.delete'), tone: 'danger' }))) return
  try {
    await call(useApi().DELETE('/team/teams/{team}', { params: { ...inWorkspace(), path: { team: team.id } } }))
    toast.success(t('teamHours.teams.deleted'))
    void reload()
  } catch (e) {
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  }
}
const strategyOptions = computed(() => [
  { value: 'workspace', label: t('teamHours.teams.sameAsWorkspace', { rule: t(`teamHours.assignment.${props.workspaceStrategy}.label`) }) },
  ...(['off', 'round_robin', 'least_busy'] as const).map((s) => ({ value: s, label: t(`teamHours.assignment.${s}.label`) })),
])
</script>

<template>
  <div>
    <header class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <h3 class="text-title font-bold">{{ t('teamHours.teams.title') }}</h3>
        <p class="mt-1 text-body text-muted">{{ t('teamHours.teams.sub') }}</p>
      </div>
      <UiButton v-if="canManage && teams.length" data-new-team @click="start(null)"><UiIcon name="plus" :size="16" />{{ t('teamHours.teams.new') }}</UiButton>
    </header>

    <UiSkeleton v-if="!loaded" class="mt-6 h-40 w-full !rounded-card" />
    <UiCard v-else-if="!teams.length" class="mt-6">
      <UiEmptyState variant="first-run" icon="building" :title="t('teamHours.teams.emptyTitle')" :body="t(canManage ? 'teamHours.teams.emptyBody' : 'teamHours.teams.emptyReadOnly')">
        <UiButton v-if="canManage" data-new-team @click="start(null)">{{ t('teamHours.teams.new') }}</UiButton>
      </UiEmptyState>
    </UiCard>
    <ul v-else class="mt-6 divide-y divide-line rounded-card border border-line bg-surface">
      <li v-for="team in teams" :key="team.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3" data-team-row>
        <div class="min-w-0 flex-1 basis-56">
          <p class="truncate font-semibold" dir="auto">{{ team.name }}</p>
          <p class="mt-0.5 text-caption text-muted">
            {{ t('teamHours.teams.members', { n: formatNumber(team.member_ids.length, locale) }, team.member_ids.length) }} · {{ strategyLabel(team) }}
          </p>
        </div>
        <div v-if="membersOf(team).length" class="flex items-center -space-x-1.5 rtl:space-x-reverse" :aria-label="membersOf(team).map((m) => m.name).join(locale === 'ar' ? '، ' : ', ')" role="img">
          <UiAvatar v-for="m in membersOf(team).slice(0, 5)" :id="m.id" :key="m.id" :name="m.name" size="sm" class="ring-2 ring-surface" />
          <span v-if="membersOf(team).length > 5" class="ps-3 text-caption text-muted" dir="ltr">+{{ formatNumber(membersOf(team).length - 5, locale) }}</span>
        </div>
        <div v-if="canManage" class="flex items-center">
          <UiButton variant="ghost" size="sm" :aria-label="t('teamHours.teams.editOne', { name: team.name })" @click="start(team)">{{ t('teamHours.teams.edit') }}</UiButton>
          <UiButton icon="trash" variant="ghost" size="sm" :label="t('teamHours.teams.deleteOne', { name: team.name })" @click="remove(team)" />
        </div>
      </li>
    </ul>

    <UiModal v-model="open" size="md" :title="t(editing ? 'teamHours.teams.editTitle' : 'teamHours.teams.new')" :dismissible="!saving">
      <form id="team-form" class="space-y-5" novalidate @submit.prevent="save">
        <UiInput v-model="name" :label="t('teamHours.teams.name')" :placeholder="t('teamHours.teams.namePlaceholder')" :error="error || undefined" :maxlength="80" dir="auto" required />
        <fieldset>
          <legend class="mb-1.5 text-sm font-medium">{{ t('teamHours.teams.pick') }}</legend>
          <p v-if="!people.length" class="text-sm text-muted">{{ t('teamHours.teams.noPeople') }}</p>
          <ul v-else class="max-h-60 divide-y divide-line overflow-y-auto rounded-control border border-line">
            <li v-for="p in people" :key="p.user_id">
              <label class="flex min-h-11 cursor-pointer items-center gap-3 px-3 py-1.5 hover:bg-paper">
                <input type="checkbox" class="size-4 accent-indigo" :checked="members.includes(p.user_id)" @change="toggle(p.user_id)">
                <UiAvatar :id="p.user_id" :name="p.name" size="sm" />
                <span class="min-w-0 flex-1 truncate" dir="auto">{{ p.name }}</span>
              </label>
            </li>
          </ul>
          <p class="mt-1.5 text-caption text-muted">{{ t('teamHours.teams.pickHint') }}</p>
        </fieldset>
        <UiSelect v-model="strategy" :label="t('teamHours.teams.assignment')" :hint="t('teamHours.teams.assignmentHint')" :options="strategyOptions" />
      </form>
      <template #footer>
        <UiButton variant="secondary" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
        <UiButton type="submit" form="team-form" :loading="saving">{{ t('teamHours.teams.save') }}</UiButton>
      </template>
    </UiModal>
  </div>
</template>
