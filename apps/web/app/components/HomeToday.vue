<script setup lang="ts">
/**
 * Home: what is waiting right now in this workspace, each tile a link to the place to deal with it (unread chats,
 * chats assigned to you, orders that need a call, new orders). The board tiles are hidden for people who cannot
 * see orders. Counts follow live updates; they are a snapshot otherwise (the pages themselves refresh).
 */
const { t, locale } = useI18n()
const session = useSessionStore()

const { data: counts, status, refresh } = useAsyncData(
  () => `home-board:${session.workspaceId}`,
  async () => {
    try {
      return (await call(useApi().GET('/orders/board', { params: { ...inWorkspace(), query: { stage: 'needs_call', per_page: 1 } } }))).counts ?? null
    } catch {
      return null // no access to orders, or orders are not rolled out here
    }
  },
  { watch: [() => session.workspaceId] },
)
const soon = settle(() => refresh(), 1500)
onRealtime((e) => (e.type === 'order.updated' || e.type === 'confirmation.escalated' || e.type === 'resync') && soon())

const badges = computed(() => session.workspace?.badges)
const loading = computed(() => status.value === 'pending' && !counts.value)
const showBoard = computed(() => loading.value || !!counts.value)
</script>

<template>
  <section aria-labelledby="today">
    <h2 id="today" class="text-sm font-semibold text-muted">{{ t('home.today.title') }}</h2>
    <div class="mt-3 grid grid-cols-2 gap-3 sm:gap-4" :class="showBoard ? 'lg:grid-cols-4' : ''">
      <UiStat :label="t('home.today.unread')" :value="badges?.unread ?? 0" to="/inbox" :hint="t('home.today.unreadHint')" />
      <UiStat :label="t('home.today.mine')" :value="badges?.assigned_to_me ?? 0" :to="{ path: '/inbox', query: { f: 'mine' } }" :hint="t('home.today.mineHint')" />
      <template v-if="showBoard">
        <UiStat
          :label="t('home.today.needsCall')"
          :value="counts?.needs_call ?? 0"
          :loading="loading"
          :tone="(counts?.needs_call ?? 0) > 0 ? 'danger' : 'default'"
          :to="{ path: '/confirmations', query: { stage: 'needs_call' } }"
          :hint="(counts?.needs_call ?? 0) > 0 ? t('home.today.needsCallHint') : t('home.today.needsCallNone')"
        />
        <UiStat
          :label="t('home.today.new')"
          :value="counts?.new ?? 0"
          :loading="loading"
          :to="{ path: '/confirmations', query: { stage: 'new' } }"
          :hint="t('home.today.awaiting', { n: formatNumber(counts?.awaiting_customer ?? 0, locale) })"
        />
      </template>
    </div>
  </section>
</template>
