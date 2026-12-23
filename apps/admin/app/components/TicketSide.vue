<script setup lang="ts">
import type { components } from '~/types/api'

/** Beside a ticket (H8, H9): triage, the seller's account (never their customers), and support access with its link. */
type Detail = components['schemas']['DeskTicketDetail']
const props = defineProps<{ ticket: Detail; agents: { id: string; name: string | null }[]; me?: string; error: string | null }>()
const emit = defineEmits<{ update: [change: { status?: Detail['status']; priority?: Detail['priority']; reason?: string | null; assignee_id?: string | null }]; ticket: [ticket: Detail] }>()
const { t, te } = useI18n()
const session = useAdminSession()
const { when, num } = useWhen()
const reason = ref('')
watch(() => props.ticket.reason, (v) => (reason.value = v ?? ''), { immediate: true })
const statuses = computed(() => (['new', 'open', 'waiting', 'solved', 'closed'] as const).map((s) => ({ value: s, label: t(`desk.statuses.${s}`) })))
const priorities = computed(() => (['low', 'normal', 'high', 'urgent'] as const).map((p) => ({ value: p, label: t(`desk.priorities.${p}`) })))
const assignees = computed(() => [{ value: '', label: t('desk.nobody') }, ...props.agents.map((a) => ({ value: a.id, label: a.id === props.me ? t('desk.you', { name: a.name ?? '' }) : a.name ?? a.id }))])
const roleWord = (r?: string | null) => (r && te(`workspace.roles.${r}`) ? t(`workspace.roles.${r}`) : r ?? '')
const asking = ref(false)
/** The selects show a choice while it is being saved; one that was refused goes back to what the ticket has. */
const pick = reactive({ status: '', priority: '', assignee: '' })
watch([() => props.ticket, () => props.error], () => Object.assign(pick, { status: props.ticket.status, priority: props.ticket.priority, assignee: props.ticket.assignee?.id ?? '' }), { immediate: true })
const access = computed(() => props.ticket.seller.workspace?.support_access ?? null)
const changedReason = computed(() => (reason.value.trim() || null) !== (props.ticket.reason ?? null))
</script>

<template>
  <UiEndPanel :title="t('desk.details')" :closable="false">
    <UiEndPanelSection :title="t('desk.triage')">
      <div v-if="session.can('platform.desk.reply')" class="flex flex-col gap-3">
        <UiSelect v-model="pick.status" :label="t('desk.status')" :options="statuses" @update:model-value="(v) => emit('update', { status: v as Detail['status'] })" />
        <UiSelect v-model="pick.priority" :label="t('desk.priority')" :options="priorities" @update:model-value="(v) => emit('update', { priority: v as Detail['priority'] })" />
        <UiSelect v-if="session.can('platform.desk.assign')" v-model="pick.assignee" :label="t('desk.assignee')" :options="assignees" @update:model-value="(v) => emit('update', { assignee_id: v || null })" />
        <template v-else><HqFact :label="t('desk.assignee')" :value="ticket.assignee?.name ?? t('desk.nobody')" /><UiButton v-if="ticket.assignee?.id !== me" size="sm" variant="secondary" @click="emit('update', { assignee_id: me ?? null })">{{ t('desk.take') }}</UiButton></template>
        <form class="flex items-end gap-2" @submit.prevent="emit('update', { reason: reason.trim() || null })">
          <div class="min-w-0 flex-1"><UiInput v-model="reason" :label="t('desk.reason')" :hint="t('desk.reasonHint')" dir="ltr" /></div>
          <UiButton v-if="changedReason" type="submit" size="sm" variant="secondary" class="mb-6">{{ t('ui.save') }}</UiButton>
        </form>
        <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
      </div>
      <HqFacts v-else>
        <HqFact :label="t('desk.status')" :value="t(`desk.statuses.${ticket.status}`)" /><HqFact :label="t('desk.priority')" :value="t(`desk.priorities.${ticket.priority}`)" /><HqFact :label="t('desk.assignee')" :value="ticket.assignee?.name ?? t('desk.nobody')" />
      </HqFacts>
    </UiEndPanelSection>

    <UiEndPanelSection :title="t('desk.sellerPanel')">
      <div v-if="ticket.seller.user" class="mb-1 flex items-center gap-2.5"><UiAvatar :id="ticket.seller.user.id" :name="ticket.seller.user.name" size="sm" /><div class="min-w-0"><p class="truncate font-semibold"><bdi>{{ ticket.seller.user.name }}</bdi></p><p class="truncate text-caption text-muted"><bdi dir="ltr">{{ ticket.seller.user.email }}</bdi></p></div></div>
      <HqFacts>
        <HqFact v-if="ticket.seller.workspace" :label="t('workspaces.name')"><bdi>{{ ticket.seller.workspace.name }}</bdi><template v-if="ticket.seller.workspace.role"> · {{ roleWord(ticket.seller.workspace.role) }}</template></HqFact>
        <HqFact v-if="ticket.seller.user" :label="t('users.security')"><span class="inline-flex flex-wrap justify-end gap-1"><UiChip :tone="ticket.seller.user.email_verified ? 'ok' : 'warn'">{{ ticket.seller.user.email_verified ? t('users.verified') : t('users.unverified') }}</UiChip><UiChip :tone="ticket.seller.user.two_factor ? 'ok' : 'mute'">{{ ticket.seller.user.two_factor ? t('states.twoFactor') : t('users.no2fa') }}</UiChip></span></HqFact>
        <HqFact v-if="ticket.seller.workspace?.suspended || ticket.seller.user?.suspended || ticket.seller.workspace?.lab" :label="t('workspaces.state')"><UiChip v-if="ticket.seller.workspace?.lab" tone="warn">{{ t('states.lab') }}</UiChip> <UiChip v-if="ticket.seller.workspace?.suspended || ticket.seller.user?.suspended" tone="bad">{{ t('actions.suspended') }}</UiChip></HqFact>
        <HqFact :label="t('desk.tickets')" :value="num(ticket.seller.tickets)" />
      </HqFacts>
      <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-caption font-medium">
        <NuxtLink v-if="ticket.seller.user && session.can('platform.users.view')" :to="`/users/${ticket.seller.user.id}`" class="relative text-indigo hit-44 hover:underline">{{ t('desk.openUser') }}</NuxtLink>
        <NuxtLink v-if="ticket.seller.workspace && session.can('platform.workspaces.view')" :to="`/workspaces/${ticket.seller.workspace.id}`" class="relative text-indigo hit-44 hover:underline">{{ t('desk.openWorkspace') }}</NuxtLink>
      </p>
    </UiEndPanelSection>

    <UiEndPanelSection v-if="ticket.seller.workspace" :title="t('access.title')">
      <template #end><UiChip :tone="access ? 'ok' : 'mute'">{{ access ? t(`access.modes.${access.mode}`) : t('access.none') }}</UiChip></template>
      <p class="text-caption text-muted">{{ access ? t('access.until', { when: when(access.expires_at), by: access.granted_by ?? '–' }) : t('access.hint') }}</p>
      <template v-if="session.can('platform.support.session') && session.can('platform.desk.reply')">
        <div v-if="asking" class="mt-3"><AccessForm :ticket-id="ticket.id" @done="(x) => x && emit('ticket', x)" /></div>
        <UiButton v-else class="mt-2.5" size="sm" variant="secondary" @click="asking = true"><UiIcon name="lock" :size="14" />{{ t('access.request') }}</UiButton>
      </template>
    </UiEndPanelSection>
  </UiEndPanel>
</template>
