<script setup lang="ts">
import type { components } from '~/types/api'
import { minutesSince, waitingFor } from '../utils/team'

/** One agent of the live view (W28): who waits for them (take over, reassign), their time in the app and the coaching notes. In the end panel; on a phone under their row. */
type Agent = components['schemas']['SupervisionLive']['agents'][number]
type Conversation = components['schemas']['Conversation']
const props = withDefaults(defineProps<{ agent: Agent; agents: Agent[]; now: number; tick: number; inline?: boolean }>(), { inline: false })
const emit = defineEmits<{ close: []; moved: [] }>()
const { t, num, time } = useReportText()
const { can } = usePermissions()
const { enabled } = useFeatures()
const session = useSessionStore()
const toast = useToast()
const { roleOf } = useTeamPeople()
const manage = computed(() => can('team.supervision.manage'))
const name = computed(() => props.agent.name ?? t('reports.agents.unnamed'))
const seeChats = () => can('inbox.conversations.view') && enabled('inbox')

// The list comes newest first and the one who waits longest is last: read on until everyone who waits is here (200 chats at
// most). Snoozed ones too: their customer still waits, and the table counts them.
const chats = useReport<Conversation[]>('live-chats', async () => {
  const { user_id: assignee, awaiting_reply } = props.agent
  const all: Conversation[] = []
  for (let cursor: string | undefined, page = 0; ; page++) {
    const res = await useApi().GET('/inbox/conversations', { params: { ...inWorkspace(), query: { assignee, status: 'open', snoozed: 'include', per_page: 50, ...(cursor ? { cursor } : {}) } } })
    if (!res.data) return res as never
    all.push(...(res.data.data as Conversation[]))
    cursor = res.data.meta?.next_cursor ?? undefined
    if (!cursor || page >= 3 || waitingFor(all).length >= awaiting_reply) return { response: res.response, data: { data: all } }
  }
}, [() => props.agent.user_id, () => props.tick])
const shownFor = ref(props.agent.user_id)
watch(() => chats.pending.value, (p) => { if (!p) shownFor.value = props.agent.user_id })
const waiting = computed(() => (shownFor.value === props.agent.user_id ? waitingFor(chats.data.value ?? []) : []))

const moving = ref<string[]>([])
const dialog = ref(false)
function reassign(ids: string[]) { moving.value = ids; dialog.value = true }
const taking = ref<string | null>(null)
async function takeOver(id: string) {
  if (taking.value) return
  taking.value = id
  try {
    await call(useApi().POST('/team/supervision/conversations/{conversation}/take-over', { params: { ...inWorkspace(), path: { conversation: id } } }))
    toast.success(t('reports.live.taken'), { action: { label: t('inbox.mentions.open'), onClick: () => void navigateTo({ path: '/inbox', query: { c: id } }) } })
    emit('moved')
  } catch (e) {
    toast.error(e instanceof ApiError ? t(problemMessageKey(e.problem)) : t('errors.generic'))
  } finally {
    taking.value = null
  }
}
const wait = (iso?: string | null) => { const m = minutesSince(iso, props.now); return m === null ? '–' : time(m * 60) }
const Panel = resolveComponent('UiEndPanel')
</script>

<template>
  <component :is="inline ? 'div' : Panel" v-bind="inline ? { class: 'space-y-2.5 pb-4' } : { title: name, subtitle: [roleOf(agent.user_id, agent.role), t(`agentStatus.${agent.status}`, agent.status)].filter(Boolean).join(' · ') }" @close="emit('close')">
    <template v-if="!inline" #avatar><UiAvatar :id="agent.user_id" :name="name" /></template>
    <section v-if="seeChats()" class="rounded-card border border-line bg-surface px-3.5 py-3" :aria-label="t('reports.live.waitingFor')">
      <header class="flex items-center justify-between gap-2"><h3 class="font-semibold">{{ t('reports.live.waitingFor') }}</h3><UiButton v-if="manage && waiting.length > 1" size="sm" @click="reassign(waiting.map((c) => c.id!))">{{ t('reports.live.reassignAll', { n: num(waiting.length) }) }}</UiButton></header>
      <UiSkeletonRows v-if="chats.pending.value && (!chats.data.value || shownFor !== agent.user_id)" shape="list" :rows="2" class="mt-2" />
      <p v-else-if="chats.failed.value" class="mt-1.5 text-danger">{{ t('errors.generic') }} <button type="button" class="relative text-indigo hit-44" @click="chats.refresh()">{{ t('inbox.retry') }}</button></p>
      <p v-else-if="!waiting.length" class="mt-1.5 text-muted">{{ t('reports.live.nobodyWaits') }}</p>
      <ul v-else class="divide-y divide-line-soft">
        <li v-for="c in waiting" :key="c.id" class="py-2.5">
          <div class="flex gap-2.5">
            <UiAvatar :id="c.contact?.id" :name="c.contact?.name ?? c.identity?.name ?? '?'" size="xs" />
            <div class="min-w-0 flex-1">
              <p class="flex items-baseline justify-between gap-2"><NuxtLink :to="{ path: '/inbox', query: { c: c.id } }" class="min-w-0 truncate font-semibold hover:text-indigo hover:underline"><bdi>{{ c.contact?.name ?? c.identity?.name ?? formatPhone(c.contact?.phone) }}</bdi></NuxtLink><span class="shrink-0 text-caption font-semibold tabular-nums" :class="c.response?.overdue ? 'text-danger' : 'text-muted'">{{ wait(c.response?.awaiting_since) }}<span v-if="c.response?.overdue" class="sr-only">{{ ' ' }}{{ t('reports.dash.overdue') }}</span></span></p>
              <p class="truncate text-caption text-muted" dir="auto">{{ c.last_message?.preview }}</p>
            </div>
          </div>
          <div v-if="manage" class="mt-1.5 flex justify-end gap-2 max-md:[&>*]:h-10 max-md:[&>*]:flex-1">
            <UiButton size="sm" variant="secondary" @click="reassign([c.id!])">{{ t('reports.live.reassign') }}</UiButton>
            <UiButton v-if="agent.user_id !== session.user?.id" size="sm" variant="secondary" :loading="taking === c.id" @click="takeOver(c.id!)">{{ t('reports.live.takeOver') }}</UiButton>
          </div>
        </li>
      </ul>
    </section>
    <AppTime :agent="agent.user_id" />
    <CoachingNotes v-if="manage" :agent="agent.user_id" :name="name" />
    <ReassignDialog v-model="dialog" :conversations="moving" :from="agent.user_id" :agents="agents" @moved="emit('moved')" />
  </component>
</template>
