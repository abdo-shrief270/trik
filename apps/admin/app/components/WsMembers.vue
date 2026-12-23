<script setup lang="ts">
import type { components } from '~/types/api'

/** The people of a workspace and its open invitations (H26). Roles and removals belong to the owner: staff act on the account, on the user page. */
type Workspace = components['schemas']['AdminWorkspace']
type Member = Workspace['members'][number]
const props = defineProps<{ ws: Workspace }>()
const { t, te } = useI18n()
const session = useAdminSession()
const { when, ago, day, num } = useWhen()
const roleWord = (r: string) => (te(`workspace.roles.${r}`) ? t(`workspace.roles.${r}`) : r)

const q = ref('')
const which = ref('')
const role = ref('')
const no2fa = computed(() => props.ws.members.filter((m) => !m.two_factor).length)
const chips = computed(() => [{ id: '', label: t('ff.all'), count: props.ws.members.length }, { id: 'no2fa', label: t('users.no2fa'), count: no2fa.value }, { id: 'unverified', label: t('users.unverified'), count: props.ws.members.filter((m) => !m.email_verified).length }])
const roles = computed(() => [...new Set(props.ws.members.map((m) => m.role))].map((r) => ({ value: r, label: roleWord(r) })))
const shown = computed(() => {
  const s = q.value.trim().toLocaleLowerCase()
  return props.ws.members.filter((m) => (!s || m.name.toLocaleLowerCase().includes(s) || m.email.toLocaleLowerCase().includes(s)) && (!role.value || m.role === role.value)
    && (which.value !== 'no2fa' || !m.two_factor) && (which.value !== 'unverified' || !m.email_verified))
})
const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('workspace.member'), primary: true },
  { id: 'role', label: t('states.staff.role') },
  { id: 'two_factor', label: t('users.twoFactor') },
  { id: 'last_active_at', label: t('users.lastActive'), class: 'text-muted' },
  { id: 'joined_at', label: t('users.joined'), class: 'text-muted' },
])
const inviteColumns = computed<HqColumn[]>(() => [
  { id: 'email', label: t('users.email'), primary: true },
  { id: 'role', label: t('states.staff.role') },
  { id: 'invited_by', label: t('workspace.invitedBy') },
  { id: 'sent_at', label: t('workspace.sentAt'), class: 'text-muted' },
  { id: 'expires_at', label: t('workspace.ends'), class: 'text-muted' },
])
const picked = ref<Member | null>(null)
const panel = ref(false)
function pick(m: Member) {
  picked.value = m
  panel.value = true
}
</script>

<template>
  <WsTab v-model:open="panel" :panel-label="t('workspace.member')">
    <template #bar>
      <HqFilterBar :label="t('ff.filters')">
        <UiSearchField v-model="q" class="w-full md:w-72" :label="t('workspace.findMember')" :placeholder="t('workspace.findMember')" />
        <UiFilterChips v-model="which" :label="t('workspace.membersTitle')" :chips="chips" class="max-w-full" />
        <HqFilter v-model="role" :label="t('states.staff.role')" :options="roles" />
      </HqFilterBar>
    </template>
    <HqCard :title="t('workspace.membersTitle')" :sub="num(ws.members.length)" flush>
      <div class="min-w-0">
        <HqTable :caption="t('workspace.membersTitle')" :columns="columns" :rows="shown" row-key="user_id" clickable :current="picked?.user_id" class="md:rounded-none md:border-0" @row-click="pick">
          <template #phone="{ row }"><HqRow press :title="row.name" :lines="[row.email, [roleWord(row.role), row.last_active_at && ago(row.last_active_at)]]" @press="pick(row)"><template #lead><UiAvatar :id="row.user_id" :name="row.name" size="sm" /></template><template #end><UiChip v-if="!row.two_factor" tone="warn">{{ t('users.no2fa') }}</UiChip></template></HqRow></template>
          <template #cell-name="{ row }">
            <button type="button" class="inline-flex max-w-full items-center gap-2.5 text-start" @click="pick(row)"><UiAvatar :id="row.user_id" :name="row.name" size="sm" /><span class="min-w-0"><span class="block font-semibold text-indigo"><bdi>{{ row.name }}</bdi></span><span class="block text-caption font-normal break-all text-muted"><bdi dir="ltr">{{ row.email }}</bdi></span></span></button>
          </template>
          <template #cell-role="{ row }"><UiChip :tone="row.role === 'owner' ? 'info' : 'mute'">{{ roleWord(row.role) }}</UiChip></template>
          <template #cell-two_factor="{ row }"><UiChip :tone="row.two_factor ? 'ok' : 'warn'">{{ t(row.two_factor ? 'workspace.on' : 'users.no2fa') }}</UiChip></template>
          <template #cell-last_active_at="{ row }">{{ row.last_active_at ? ago(row.last_active_at) : '–' }}</template>
          <template #cell-joined_at="{ row }">{{ day(row.joined_at) }}</template>
          <template #empty><UiEmptyState variant="filtered" compact :title="t('users.none')"><UiButton size="sm" variant="secondary" @click="q = ''; which = ''; role = ''">{{ t('states.empty.clearFilter') }}</UiButton></UiEmptyState></template>
        </HqTable>
      </div>
    </HqCard>
    <HqCard :title="t('workspace.invitations')" :sub="num(ws.invitations?.length ?? 0)" flush>
      <UiEmptyState v-if="!ws.invitations?.length" compact icon="mail" :title="t('workspace.noInvitations')" />
      <div v-else class="min-w-0">
        <HqTable :caption="t('workspace.invitations')" :columns="inviteColumns" :rows="ws.invitations" class="md:rounded-none md:border-0">
          <template #phone="{ row }"><HqRow :title="row.email" :lines="[[row.custom_role ?? roleWord(row.role), row.invited_by], [`${t('workspace.sentAt')}: ${when(row.sent_at)}`, `${t('workspace.ends')}: ${when(row.expires_at)}`]]" /></template>
          <template #cell-email="{ row }"><bdi class="font-semibold break-all" dir="ltr">{{ row.email }}</bdi></template>
          <template #cell-role="{ row }">{{ row.custom_role ?? roleWord(row.role) }}</template>
          <template #cell-invited_by="{ row }"><bdi>{{ row.invited_by ?? '–' }}</bdi></template>
          <template #cell-sent_at="{ row }">{{ when(row.sent_at) }}</template>
          <template #cell-expires_at="{ row }">{{ when(row.expires_at) }}</template>
        </HqTable>
      </div>
      <template #footer>{{ t('workspace.inviteOwner') }}</template>
    </HqCard>
    <p class="text-caption text-muted">{{ t('workspace.staffNever') }}</p>

    <template v-if="picked" #panel>
      <UiEndPanel :title="picked.name" :subtitle="`${roleWord(picked.role)} · ${t('workspace.joined', { when: day(picked.joined_at) })}`" @close="picked = null">
        <template #avatar><UiAvatar :id="picked.user_id" :name="picked.name" /></template>
        <UiEndPanelSection :title="t('workspace.account')">
          <HqFacts>
            <HqFact :label="t('users.email')"><bdi class="break-all" dir="ltr">{{ picked.email }}</bdi></HqFact>
            <HqFact :label="t('users.verification')"><UiChip :tone="picked.email_verified ? 'ok' : 'warn'">{{ t(picked.email_verified ? 'users.verified' : 'users.unverified') }}</UiChip></HqFact>
            <HqFact :label="t('users.twoFactor')"><UiChip :tone="picked.two_factor ? 'ok' : 'warn'">{{ t(picked.two_factor ? 'workspace.on' : 'users.no2fa') }}</UiChip></HqFact>
            <HqFact :label="t('users.lastActive')" :value="when(picked.last_active_at)" />
            <HqFact :label="t('users.joined')" :value="day(picked.joined_at)" />
          </HqFacts>
        </UiEndPanelSection>
        <UiEndPanelSection :title="t('workspace.staffCan')">
          <p class="text-caption text-muted">{{ t('workspace.staffCanBody') }}</p>
          <UiButton v-if="session.can('platform.users.view')" class="mt-2.5" block :to="`/users/${picked.user_id}`">{{ t('workspace.openUser') }}</UiButton>
        </UiEndPanelSection>
      </UiEndPanel>
    </template>
  </WsTab>
</template>
