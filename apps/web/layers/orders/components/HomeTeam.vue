<script setup lang="ts">
import { teamNow } from '../utils/home'

/** Home: who is on now and how many open chats each one has (#86). Follows status changes live; hidden from people who can't see the team. */
const { t, locale } = useI18n()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled } = useFeatures()
const allowed = computed(() => enabled('inbox') && can('workspace.members.view'))
const { data, refresh } = useAsyncData(
  () => `home-team:${session.workspaceId}`,
  async () => {
    if (!allowed.value) return []
    try {
      return (await call(useApi().GET('/team/agents', { params: inWorkspace() }))).data ?? []
    } catch {
      return []
    }
  },
  { watch: [allowed, () => session.workspaceId], default: () => [] },
)
const soon = settle(() => refresh(), 2000)
onRealtime((e) => (e.type === 'agent.status_changed' || e.type === 'resync') && allowed.value && soon())
const agents = computed(() => teamNow(data.value, session.user?.id))
const dot = (s: string) => (s === 'online' ? 'bg-success' : s === 'away' ? 'bg-warning' : 'bg-line-strong')
const chats = (n: number) => t('home.team.chats', { n: formatNumber(n, locale.value) }, n)
</script>

<template>
  <HomeCard v-if="agents.length > 1" :title="t('home.team.title')">
    <ul class="mt-2.5 space-y-2.5">
      <li v-for="a in agents" :key="a.user_id" class="flex items-center gap-2.5">
        <UiAvatar :id="a.user_id" :name="a.name || '?'" size="xs" />
        <span class="min-w-0 flex-1 truncate">{{ a.user_id === session.user?.id ? t('home.team.you', { name: isolate(a.name) }) : isolate(a.name) }}</span>
        <span class="text-caption text-muted">{{ a.status === 'online' ? chats(a.open_conversations) : t(`agentStatus.${a.status}`) }}</span>
        <span class="size-2 shrink-0 rounded-pill" :class="dot(a.status)" aria-hidden="true" />
        <span v-if="a.status === 'online'" class="sr-only">{{ t('agentStatus.online') }}</span>
      </li>
    </ul>
  </HomeCard>
</template>
