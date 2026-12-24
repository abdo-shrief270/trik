<script setup lang="ts">
import type { components } from '~/types/api'
import type { SettingsColumn } from '../../utils/phoneTable'
import {
  canManageMember,
  choiceValue,
  parseChoice,
  peopleByRole,
  roleDescription,
  roleChoices,
  roleLabel as roleName,
  whatsappShare,
  type ApiRole,
  type RoleName,
} from '../../utils/team'

/** S4: the people of this workspace, the invitations waiting, and the roles (built-in and your own). */
type Invitation = components['schemas']['Invitation']
/** A member as this page uses it (the schema leaves every field optional). */
interface Member {
  user_id: string
  name: string | null
  email: string | null
  role: RoleName
  custom_role: { id: string; name: string } | null
}

const { t, te, locale } = useI18n()
const when = useWhen()
const session = useSessionStore()
const toast = useToast()
const { can } = usePermissions()
useHead({ title: () => `${t('team.title')} · ${t('brand.name')}` })

// a link from Trik support ("let us in") names this page: the permission lives in Privacy now (S27)
const route = useRoute()
if (typeof route.query.support_request === 'string') void navigateTo({ path: '/settings/privacy', query: route.query, hash: '#support' }, { replace: true })
const canManage = computed(() => can('workspace.members.manage'))
const me = computed(() => ({
  id: session.user?.id ?? '',
  role: session.workspace?.role as RoleName | undefined,
  canManage: canManage.value,
}))

const {
  data: members,
  refresh: refreshMembers,
  status: membersStatus,
  error: membersError,
} = useAsyncData(() => `team-members:${session.workspaceId}`, async (): Promise<Member[]> =>
  (
    (await call(useApi().GET('/workspace/members', { params: { ...inWorkspace(), query: { per_page: 100 } } }))).data ??
    []
  ).flatMap((m) =>
    m.user_id && m.role
      ? [
          {
            user_id: m.user_id,
            name: m.name ?? null,
            email: m.email ?? null,
            role: m.role as RoleName,
            custom_role:
              m.custom_role?.id && m.custom_role.name ? { id: m.custom_role.id, name: m.custom_role.name } : null,
          },
        ]
      : [],
  ),
)
const { data: invitations, refresh: refreshInvitations } = useAsyncData(
  () => `team-invitations:${session.workspaceId}`,
  async () =>
    (await call(useApi().GET('/workspace/invitations', { params: { ...inWorkspace(), query: { per_page: 100 } } })))
      .data ?? [],
)
// Built-in roles (with their names and descriptions in both languages, #83), then the workspace's own.
const { data: roles, refresh: refreshRoles } = useAsyncData(() => `team-roles:${session.workspaceId}`, async (): Promise<ApiRole[]> =>
  (await call(useApi().GET('/workspace/roles', { params: inWorkspace() }))).data ?? [],
)

/** The app's own word for a built-in role, for an API that sends no label. */
const ownWord = (role: string) => (te(`roles.${role}`) ? t(`roles.${role}`) : null)
// Only what this person may give: owner by owners only, and nothing above their own permissions.
const choices = computed(() => roleChoices(roles.value ?? [], { role: me.value.role, can }, locale.value, ownWord))
const firstChoice = computed(() => (choices.value.find((c) => c.value === 'agent') ?? choices.value[0])?.value ?? 'agent')
function roleLabel(role: string, custom?: { name?: string | undefined } | null) {
  if (role === 'custom' && custom?.name) return custom.name
  const known = (roles.value ?? []).find((r) => r.built_in && r.id === role)
  return known ? roleName(known, locale.value, ownWord) : (ownWord(role) ?? role)
}
function fail(e: unknown) {
  toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
}

// ---- invite
const inviteOpen = ref(false)
const invite = reactive({ email: '', choice: 'agent' })
const inviteError = ref<string | undefined>()
const inviting = ref(false)
const lastLink = ref<{ email: string; url: string } | null>(null)

function openInvite() {
  Object.assign(invite, { email: '', choice: firstChoice.value })
  inviteError.value = undefined
  lastLink.value = null
  inviteOpen.value = true
}

async function sendInvite() {
  const problem = checkEmail(invite.email)
  inviteError.value = problem ? t(`forms.${problem}`) : undefined
  if (problem) return
  inviting.value = true
  try {
    const res = await call(
      useApi().POST('/workspace/invitations', {
        params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() } },
        body: { email: invite.email.trim(), ...parseChoice(invite.choice) },
      }),
    )
    lastLink.value = { email: res.data.email, url: res.data.url }
    toast.success(t('team.invited', { email: res.data.email }))
    await refreshInvitations()
  } catch (e) {
    if (e instanceof ApiError && e.field('email')) inviteError.value = t('forms.email')
    else fail(e)
  } finally {
    inviting.value = false
  }
}

async function copyLink(url: string) {
  try {
    await navigator.clipboard.writeText(url)
    toast.success(t('team.copied'))
  } catch {
    toast.error(t('errors.generic'))
  }
}
const shareText = computed(() => t('team.shareText', { workspace: session.workspace?.name ?? '' }))

// ---- invitations
const revoking = ref<string | null>(null)
async function revoke(i: Invitation) {
  revoking.value = i.id
  try {
    await call(
      useApi().DELETE('/workspace/invitations/{invitation}', {
        params: { ...inWorkspace(), path: { invitation: i.id } },
      }),
    )
    toast.success(t('team.revoked', { email: i.email }))
    await refreshInvitations()
  } catch (e) {
    fail(e)
  } finally {
    revoking.value = null
  }
}
const resending = ref<string | null>(null)
async function resend(i: Invitation) {
  resending.value = i.id
  try {
    await call(
      useApi().POST('/workspace/invitations', {
        params: { header: { ...inWorkspace().header, 'Idempotency-Key': crypto.randomUUID() } },
        body: { email: i.email, role: i.role, custom_role_id: i.custom_role?.id ?? null },
      }),
    )
    toast.success(t('team.invited', { email: i.email }))
    await refreshInvitations()
  } catch (e) {
    fail(e)
  } finally {
    resending.value = null
  }
}

// ---- members
const saving = ref<string | null>(null)
// "Change role" opens the same picker as the invitation: every role with its description and what it can do.
const changing = ref<Member | null>(null)
const newRole = ref('')
const changeOpen = computed({
  get: () => changing.value !== null,
  set: (v) => {
    if (!v) changing.value = null
  },
})
function openChange(m: Member) {
  newRole.value = choiceValue(m.role, m.custom_role?.id)
  changing.value = m
}
async function saveChange() {
  const m = changing.value
  if (!m) return
  if (newRole.value !== choiceValue(m.role, m.custom_role?.id)) await changeRole(m, newRole.value)
  changing.value = null
}
async function changeRole(m: Member, value: string) {
  saving.value = m.user_id
  try {
    await call(
      useApi().PATCH('/workspace/members/{user}', {
        params: { ...inWorkspace(), path: { user: m.user_id } },
        body: parseChoice(value),
      }),
    )
    toast.success(t('team.roleChanged', { name: m.name ?? m.email ?? '' }))
  } catch (e) {
    fail(e)
  } finally {
    saving.value = null
    await refreshMembers()
  }
}

const removing = ref<Member | null>(null)
const removeOpen = computed({
  get: () => removing.value !== null,
  set: (v) => {
    if (!v) removing.value = null
  },
})
const removeBusy = ref(false)
async function confirmRemove() {
  if (!removing.value) return
  removeBusy.value = true
  try {
    await call(
      useApi().DELETE('/workspace/members/{user}', {
        params: { ...inWorkspace(), path: { user: removing.value.user_id } },
      }),
    )
    toast.success(t('team.removed', { name: removing.value.name ?? removing.value.email ?? '' }))
    removing.value = null
    await refreshMembers()
  } catch (e) {
    fail(e)
  } finally {
    removeBusy.value = false
  }
}

// ---- the lists
const search = ref('')
const { teams } = useTeams()
const shown = computed(() => {
  const q = search.value.trim().toLocaleLowerCase()
  return (members.value ?? []).filter((m) => !q || `${m.name ?? ''} ${m.email ?? ''}`.toLocaleLowerCase().includes(q))
})
const teamsOf = (m: Member) => teams.value.filter((x) => x.member_ids.includes(m.user_id)).map((x) => x.name).join(' · ')
const memberColumns = computed<SettingsColumn[]>(() => [
  { id: 'member', label: t('settingsUi.team.member'), primary: true },
  { id: 'role', label: t('team.role'), phone: 'none' },
  ...(teams.value.length ? [{ id: 'teams', label: t('settingsUi.profile.teams'), phone: 'none' as const }] : []),
  ...(canManage.value ? [{ id: 'actions', label: t('settingsUi.actions'), hideLabel: true, align: 'end' as const, class: 'w-px whitespace-nowrap' }] : []),
])
const invitationColumns = computed<SettingsColumn[]>(() => [
  { id: 'email', label: t('auth.email'), primary: true },
  { id: 'role', label: t('team.role'), phone: 'chip' },
  { id: 'status', label: t('settingsUi.status'), phone: 'chip' },
  { id: 'expires', label: t('settingsUi.team.expires'), class: 'whitespace-nowrap', phoneLabel: true },
  { id: 'by', label: t('settingsUi.team.by'), phoneLabel: true },
  ...(canManage.value ? [{ id: 'actions', label: t('settingsUi.actions'), hideLabel: true, align: 'end' as const, class: 'w-px whitespace-nowrap' }] : []),
])
const people = computed(() => peopleByRole(members.value ?? []))
const peopleIn = (r: ApiRole) => people.value[r.built_in ? r.id! : `custom:${r.id}`] ?? 0
const roleColumns = computed<SettingsColumn[]>(() => [
  { id: 'role', label: t('team.role'), primary: true },
  { id: 'people', label: t('settingsUi.team.peopleHead'), numeric: true, align: 'start', phone: 'end' },
  { id: 'does', label: t('settingsUi.team.canDo') },
  ...(mayEditRoles.value ? [{ id: 'actions', label: t('settingsUi.actions'), hideLabel: true, align: 'end' as const, class: 'w-px', phone: 'none' as const }] : []),
])
const sections = computed(() => [
  { id: 'members', label: t('settingsUi.team.members'), count: members.value?.length },
  { id: 'invitations', label: t('team.invitations'), count: invitations.value?.length },
  { id: 'roles', label: t('settingsUi.team.roles'), count: roles.value?.length },
])

// ---- seats, from the plan (only for someone who sees billing)
const { enabled } = useFeatures()
const { data: plan } = useAsyncData(() => `team-seats:${session.workspaceId}:${can('billing.subscription.view') && enabled('billing')}`, async () => {
  if (!can('billing.subscription.view') || !enabled('billing')) return null
  try { return (await call(useApi().GET('/billing/subscription', { params: inWorkspace() }))).data.plan } catch { return null }
})

// ---- a role in the end panel
const mayEditRoles = computed(() => can('workspace.roles.manage'))
const { item: roleOpen, panel, dirty: roleDirty, open: openRole } = useDirtyPanel<{ role: ApiRole | null; from: ApiRole | null }>()
/** The API refuses it (`cannot-edit-own-role`), so nobody takes a permission away from themselves by mistake. */
const ownRole = computed(() => (members.value ?? []).find((m) => m.user_id === me.value.id)?.custom_role?.id ?? null)
async function roleSaved(id: string) {
  await refreshRoles()
  const saved = roles.value?.find((r) => r.id === id)
  await openRole(saved ? { role: saved, from: null } : undefined, true)
}
async function roleDeleted() {
  await openRole(undefined, true)
  await refreshRoles()
}
// a dialog about a person or an invitation of the workspace just left closes with it
watch(() => session.workspaceId, () => { changing.value = removing.value = lastLink.value = null; inviteOpen.value = false })
</script>

<template>
  <SettingsFrame v-model:aside-open="panel" :subtitle="t('settingsUi.team.sub')" permission="workspace.members.view" wide panel :aside-label="t('settingsUi.team.role')">
    <template v-if="canManage" #actions><UiButton variant="secondary" data-invite @click="openInvite"><UiIcon name="plus" :size="16" />{{ t('team.invite') }}</UiButton></template>
    <template #tabs><SettingsJump :label="t('team.title')" :sections="sections" /></template>

    <SettingsCard id="members" :title="t('settingsUi.team.members')">
      <template v-if="plan" #description>
        <span class="font-medium" :class="(members?.length ?? 0) >= plan.seats ? 'text-warning' : 'text-soft'">{{ t('settingsUi.team.seats', { n: formatNumber(members?.length ?? 0, locale), seats: formatNumber(plan.seats, locale), plan: locale === 'ar' ? plan.names.ar : plan.names.en }, plan.seats) }}</span>
        {{ t('settingsUi.team.seatsHint') }} <NuxtLink to="/settings/billing" class="text-indigo hover:underline">{{ t('settingsUi.seePlans') }}</NuxtLink>
      </template>
      <template #actions><UiSearchField v-model="search" class="w-full md:w-52" :label="t('settingsUi.team.search')" :placeholder="t('settingsUi.team.search')" /></template>
      <SettingsTable :caption="t('settingsUi.team.members')" :columns="memberColumns" :rows="shown" row-key="user_id" :loading="membersStatus === 'pending' && !members" :skeleton-rows="3" :error="!!membersError">
        <template #cell-member="{ row }">
          <span class="flex min-w-0 items-center gap-2.5">
            <UiAvatar :id="row.user_id" :name="row.name ?? row.email ?? '?'" size="sm" />
            <span class="min-w-0">
              <span class="block truncate font-medium"><bdi>{{ row.name ?? '—' }}</bdi> <span v-if="row.user_id === me.id" class="font-normal text-muted">({{ t('team.you') }})</span></span>
              <span class="block truncate text-caption text-muted" dir="ltr">{{ row.email }}</span>
            </span>
          </span>
        </template>
        <template #phone-member="{ row }">
          <span class="flex min-w-0 items-start gap-2.5">
            <UiAvatar :id="row.user_id" :name="row.name ?? row.email ?? '?'" size="sm" />
            <span class="min-w-0">
              <span class="block truncate"><bdi>{{ row.name ?? '—' }}</bdi> <span v-if="row.user_id === me.id" class="font-normal text-muted">({{ t('team.you') }})</span></span>
              <span class="mt-0.5 flex flex-wrap items-center gap-x-1.5 gap-y-1 text-caption font-normal text-muted"><UiChip :tone="row.role === 'owner' ? 'info' : row.role === 'custom' ? 'out' : 'mute'">{{ roleLabel(row.role, row.custom_role) }}</UiChip>{{ teamsOf(row) }}</span>
              <span class="mt-0.5 block truncate text-caption font-normal text-muted" dir="ltr" :class="locale === 'ar' ? 'text-end' : ''">{{ row.email }}</span>
            </span>
          </span>
        </template>
        <template #phone-actions="{ row }">
          <span v-if="canManageMember(me, row)" data-member-menu><RowMenu v-slot="{ close }" :label="t('settingsUi.team.actionsFor', { name: row.name ?? row.email ?? '' })">
            <UiMenuItem icon="edit" data-change-role @click="close(false); openChange(row)">{{ t('team.changeRole') }}</UiMenuItem>
            <UiMenuDivider />
            <UiMenuItem icon="trash" tone="danger" @click="close(false); removing = row">{{ t('team.remove') }}</UiMenuItem>
          </RowMenu></span>
        </template>
        <template #cell-role="{ row }"><UiChip :tone="row.role === 'owner' ? 'info' : row.role === 'custom' ? 'out' : 'mute'">{{ roleLabel(row.role, row.custom_role) }}</UiChip></template>
        <template #cell-teams="{ row }">{{ teamsOf(row) || '—' }}</template>
        <template #cell-actions="{ row }">
          <span v-if="canManageMember(me, row)" class="inline-flex items-center gap-1">
            <UiButton variant="secondary" size="sm" :loading="saving === row.user_id" :aria-label="t('team.changeRoleOf', { name: row.name ?? row.email ?? '' })" data-change-role @click="openChange(row)">{{ t('team.changeRole') }}</UiButton>
            <UiButton variant="ghost" size="sm" icon="trash" :label="t('team.removeOf', { name: row.name ?? row.email ?? '' })" @click="removing = row" />
          </span>
          <span v-else />
        </template>
        <template #empty><UiEmptyState variant="filtered" compact :title="t('settingsUi.team.nobody')"><UiButton size="sm" variant="secondary" @click="search = ''">{{ t('settingsUi.clearSearch') }}</UiButton></UiEmptyState></template>
        <template #error><UiErrorState compact :message="t('errors.generic')" @retry="refreshMembers()" /></template>
      </SettingsTable>
    </SettingsCard>

    <SettingsCard id="invitations" :title="t('team.invitations')" :description="t('settingsUi.team.invitationsSub')">
      <SettingsTable :caption="t('team.invitations')" :columns="invitationColumns" :rows="invitations ?? []">
        <template #cell-email="{ row }"><span class="break-all" dir="ltr">{{ row.email }}</span></template>
        <template #cell-role="{ row }"><UiChip>{{ roleLabel(row.role, row.custom_role) }}</UiChip></template>
        <template #cell-status="{ row }"><UiChip :tone="row.status === 'expired' ? 'warn' : 'info'">{{ t(`team.status.${row.status}`) }}</UiChip></template>
        <template #phone-actions="{ row }">
          <RowMenu v-slot="{ close }" :label="t('settingsUi.team.actionsFor', { name: row.email })">
            <UiMenuItem icon="send" @click="close(); resend(row)">{{ t('team.resend') }}</UiMenuItem>
            <UiMenuDivider />
            <UiMenuItem icon="x" tone="danger" @click="close(); revoke(row)">{{ t('team.revoke') }}</UiMenuItem>
          </RowMenu>
        </template>
        <template #cell-expires="{ row }">{{ when(row.expires_at) || '—' }}</template>
        <template #cell-by="{ row }">{{ row.invited_by?.name ?? '—' }}</template>
        <template #cell-actions="{ row }">
          <span class="inline-flex flex-wrap gap-1 unstacked:flex-nowrap">
            <UiButton variant="secondary" size="sm" :loading="resending === row.id" @click="resend(row)">{{ t('team.resend') }}</UiButton>
            <UiButton variant="danger-quiet" size="sm" :loading="revoking === row.id" @click="revoke(row)">{{ t('team.revoke') }}</UiButton>
          </span>
        </template>
        <template #empty><UiEmptyState compact :title="t('settingsUi.team.noInvitations')" :body="t('settingsUi.team.noInvitationsBody')" /></template>
      </SettingsTable>
    </SettingsCard>

    <SettingsCard id="roles" :title="t('settingsUi.team.roles')" :description="t('settingsUi.team.rolesSub')">
      <template v-if="mayEditRoles" #actions><UiButton size="sm" variant="secondary" data-new-role @click="openRole({ role: null, from: roles?.find((r) => r.id === 'agent') ?? null })"><UiIcon name="plus" :size="14" />{{ t('settingsUi.team.newRole') }}</UiButton></template>
      <SettingsTable :caption="t('settingsUi.team.roles')" :columns="roleColumns" :rows="roles ?? []" clickable :current="roleOpen?.role?.id" @row-click="openRole({ role: $event, from: null })">
        <template #cell-role="{ row }">
          <span class="inline-flex flex-wrap items-center gap-1.5">
            <button type="button" class="relative text-start font-medium hit-44 hover:text-indigo" data-role @click="openRole({ role: row, from: null })">{{ roleName(row, locale, ownWord) }}</button>
            <UiChip :tone="row.built_in ? 'mute' : 'out'">{{ t(row.built_in ? 'settingsUi.team.builtIn' : 'settingsUi.team.custom') }}</UiChip>
          </span>
        </template>
        <template #cell-people="{ row }">{{ formatNumber(peopleIn(row), locale) }}</template>
        <template #cell-does="{ row }"><span class="text-soft">{{ roleDescription(row, locale) || '—' }}</span></template>
        <template #cell-actions="{ row }"><UiButton icon="copy" size="sm" variant="ghost" :label="t('settingsUi.team.copyRole', { name: roleName(row, locale, ownWord) })" @click="openRole({ role: null, from: row })" /></template>
      </SettingsTable>
      <template #footer><a :href="helpUrl('roles', locale)" target="_blank" rel="noopener" class="text-indigo hover:underline">{{ t('team.rolesGuide') }}<span class="sr-only">{{ t('ui.newTab') }}</span></a></template>
    </SettingsCard>


    <UiModal v-model="inviteOpen" :title="t('team.inviteTitle')">
      <div v-if="lastLink" class="space-y-4">
        <p class="flex items-start gap-2 rounded-control bg-success-bg px-4 py-3 text-success" role="status">
          <UiIcon name="check" :size="18" class="mt-0.5" />{{ t('team.sentTo', { email: lastLink.email }) }}
        </p>
        <p class="text-muted">{{ t('team.linkHint') }}</p>
        <p class="rounded-control border border-line bg-surface-sunken px-3 py-2 font-mono text-caption break-all" dir="ltr">
          {{ lastLink.url }}
        </p>
        <div class="flex flex-wrap gap-2">
          <UiButton variant="secondary" @click="copyLink(lastLink.url)"
            ><UiIcon name="copy" :size="18" />{{ t('team.copy') }}</UiButton
          >
          <UiButton
            variant="secondary"
            :to="whatsappShare(shareText, lastLink.url)"
            target="_blank"
            rel="noopener noreferrer"
            >{{ t('team.shareWhatsapp') }}</UiButton
          >
        </div>
      </div>
      <form v-else id="invite-form" class="space-y-5" novalidate @submit.prevent="sendInvite">
        <UiInput
          v-model="invite.email"
          :label="t('auth.email')"
          type="email"
          autocomplete="off"
          dir="ltr"
          :error="inviteError"
        />
        <RolePicker v-model="invite.choice" :label="t('team.role')" :choices="choices" />
      </form>
      <template #footer>
        <template v-if="lastLink">
          <UiButton variant="secondary" @click="lastLink = null">{{ t('team.inviteAnother') }}</UiButton>
          <UiButton @click="inviteOpen = false">{{ t('team.done') }}</UiButton>
        </template>
        <template v-else>
          <UiButton variant="secondary" @click="inviteOpen = false">{{ t('ui.cancel') }}</UiButton>
          <UiButton type="submit" form="invite-form" :loading="inviting">{{ t('team.send') }}</UiButton>
        </template>
      </template>
    </UiModal>

    <UiModal v-model="changeOpen" :title="t('team.roleOf', { name: changing?.name ?? changing?.email ?? '' })">
      <RolePicker v-model="newRole" :label="t('team.role')" :choices="choices" />
      <template #footer>
        <UiButton variant="secondary" @click="changing = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton :loading="saving !== null" @click="saveChange">{{ t('team.saveRole') }}</UiButton>
      </template>
    </UiModal>

    <UiModal
      v-model="removeOpen"
      size="sm"
      :title="t('team.removeTitle', { name: removing?.name ?? removing?.email ?? '' })"
    >
      <p >{{ t('team.removeBody') }}</p>
      <template #footer>
        <UiButton variant="secondary" @click="removing = null">{{ t('ui.cancel') }}</UiButton>
        <UiButton variant="danger" :loading="removeBusy" @click="confirmRemove">{{ t('team.remove') }}</UiButton>
      </template>
    </UiModal>
    <template v-if="roleOpen" #aside>
      <RoleEditor :key="roleOpen.role?.id ?? `new-${roleOpen.from?.id}`" :role="roleOpen.role" :from="roleOpen.from" :roles="roles ?? []" :people="roleOpen.role ? peopleIn(roleOpen.role) : 0" :may-edit="mayEditRoles" :mine="!!roleOpen.role && roleOpen.role.id === ownRole" @close="openRole(undefined)" @saved="roleSaved" @deleted="roleDeleted" @dirty="roleDirty = $event" />
    </template>
  </SettingsFrame>
</template>
