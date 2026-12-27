<script setup lang="ts">
import type { components } from '~/types/api'

/** Users (H6): everyone with a Trik account, their security at a glance, and the account beside the list. Never a password, a code or a token. */
type Row = components['schemas']['AdminUserRow']

const { t, te } = useI18n()
const session = useAdminSession()
const { when, day, num } = useWhen()
useHead({ title: () => `${t('nav.users')} · Trik HQ` })

const q = ref('')
const filter = ref('')
const searched = ref('')
const { items, next, loading, loadingMore, failed, load, more, refresh } = useCursorList<Row>(async (cursor) => {
  const term = q.value.trim()
  const res = await adminCall(() => useAdminApi().GET('/admin/users', { params: { query: { per_page: 50, ...(term ? { q: term } : {}), ...(filter.value ? { filter: filter.value as 'locked' } : {}), ...(cursor ? { cursor } : {}) } } }))
  searched.value = term
  return res
})
onMounted(() => load())
useLive('users', refresh, { gap: 10_000, when: () => q.value.trim() === searched.value })
watch(filter, () => load())
function clear() {
  q.value = ''
  if (filter.value) filter.value = ''
  else load()
}
const chips = computed(() => [{ id: '', label: t('users.everyone') }, ...(['unverified', 'no_two_factor', 'locked', 'staff'] as const).map((f) => ({ id: f, label: t(`users.filters.${f}`) }))])
const roleWord = (r: string) => (te(`workspace.roles.${r}`) ? t(`workspace.roles.${r}`) : r)
const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('users.nameEmail'), primary: true },
  { id: 'workspace', label: t('users.workspaceRole') },
  { id: 'security', label: t('users.security') },
  { id: 'created_at', label: t('users.joined'), class: 'text-muted unstacked:whitespace-nowrap' },
  { id: 'last_active_at', label: t('users.lastActive'), class: 'text-muted' },
])

const picked = ref<Row | null>(null)
const detail = ref<AdminUser | null>(null)
const detailFailed = ref(false)
const panel = ref(false)
async function pick(r: Row) {
  picked.value = r
  panel.value = true
  detail.value = null
  detailFailed.value = false
  try {
    const res = (await adminCall(() => useAdminApi().GET('/admin/users/{user}', { params: { path: { user: r.id } } }))).data
    if (picked.value?.id === r.id) detail.value = res
  } catch {
    if (picked.value?.id === r.id) detailFailed.value = true
  }
}
const { dialog, explain, allowed, act } = useUserActions((u) => { detail.value = u; load() })
const actions = computed(() => (detail.value ? allowed({ ...detail.value, locked: detail.value.sign_in.locked }) : []))
</script>

<template>
  <UiFrame v-model:aside-open="panel" :title="t('nav.users')" :aside-label="t('workspace.account')">
    <template #topbar><HqSub>{{ t('users.sub') }}</HqSub></template>
    <HqFilterBar :label="t('ff.filters')">
      <UiSearchField v-model="q" class="w-full md:w-72" :label="t('users.search')" :placeholder="t('users.searchHint')" @search="load()" />
      <UiFilterChips v-model="filter" :label="t('users.security')" :chips="chips" class="max-w-full" />
    </HqFilterBar>
    <div class="min-w-0">
      <HqTable
        :caption="t('nav.users')" :columns="columns" :rows="items" :stack-below="680" clickable :current="picked?.id" class="md:rounded-none md:border-x-0 md:border-t-0"
        :loading="loading" :error="failed" :loaded="items.length" :has-more="!!next && !loading" :loading-more="loadingMore" @load-more="more" @row-click="pick"
      >
        <template #phone="{ row }"><HqRow press :title="row.name" :end="when(row.last_active_at)" :lines="[row.email, row.staff_role ? undefined : row.first_workspace && [row.first_workspace.name, roleWord(row.first_workspace.role), row.workspaces > 1 && t('users.andMore', { n: num(row.workspaces - 1) })]]" @press="pick(row)"><template #lead><UiAvatar :id="row.id" :name="row.name" size="sm" /></template><span v-if="row.staff_role" class="inline-flex items-center gap-1.5"><span class="rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold text-white">{{ t('shell.staff') }}</span>{{ t(`roles.${row.staff_role}`) }}</span><span class="inline-flex flex-wrap gap-1">
            <UiChip :tone="row.email_verified ? 'ok' : 'warn'">{{ row.email_verified ? t('users.verified') : t('users.unverified') }}</UiChip>
            <UiChip v-if="row.suspended" tone="bad">{{ t('actions.suspended') }}</UiChip><UiChip v-else-if="row.locked" tone="bad">{{ t('users.lockedShort') }}</UiChip>
            <UiChip :tone="row.two_factor ? 'ok' : 'warn'">{{ row.two_factor ? t('states.twoFactor') : t('users.no2fa') }}</UiChip>
          </span></HqRow></template>
        <template #cell-name="{ row }">
          <span class="inline-flex max-w-full items-center gap-2.5"><UiAvatar :id="row.id" :name="row.name" size="sm" /><span class="min-w-0"><NuxtLink :to="`/users/${row.id}`" class="relative font-semibold text-indigo hit-44 hover:underline"><bdi>{{ row.name }}</bdi></NuxtLink><span class="block text-caption font-normal break-all text-muted"><bdi dir="ltr">{{ row.email }}</bdi></span></span></span>
        </template>
        <template #cell-workspace="{ row }">
          <span v-if="row.staff_role" class="inline-flex items-center gap-1.5"><span class="rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold text-white">{{ t('shell.staff') }}</span>{{ t(`roles.${row.staff_role}`) }}</span>
          <template v-else-if="row.first_workspace"><bdi>{{ row.first_workspace.name }}</bdi> · {{ roleWord(row.first_workspace.role) }}<span v-if="row.workspaces > 1" class="block text-caption text-muted">{{ t('users.andMore', { n: num(row.workspaces - 1) }) }}</span></template>
          <span v-else class="text-muted">–</span>
        </template>
        <template #cell-security="{ row }">
          <span class="inline-flex flex-wrap gap-1">
            <UiChip :tone="row.email_verified ? 'ok' : 'warn'">{{ row.email_verified ? t('users.verified') : t('users.unverified') }}</UiChip>
            <UiChip v-if="row.suspended" tone="bad">{{ t('actions.suspended') }}</UiChip><UiChip v-else-if="row.locked" tone="bad">{{ t('users.lockedShort') }}</UiChip>
            <UiChip :tone="row.two_factor ? 'ok' : 'warn'">{{ row.two_factor ? t('states.twoFactor') : t('users.no2fa') }}</UiChip>
          </span>
        </template>
        <template #cell-created_at="{ row }">{{ day(row.created_at) }}</template>
        <template #cell-last_active_at="{ row }">{{ when(row.last_active_at) }}</template>
        <template #empty>
          <UiEmptyState v-if="searched || filter" variant="filtered" :title="t('users.none')" :body="searched ? t('states.empty.searchBody', { q: searched }) : t('ff.noneBody')"><UiButton variant="secondary" @click="clear">{{ t('states.empty.clearSearch') }}</UiButton></UiEmptyState>
          <UiEmptyState v-else icon="user" :title="t('states.empty.usersTitle')" :body="t('states.empty.usersBody')" />
        </template>
        <template #error><UiErrorState :message="t('states.error.list')" :retrying="loading" @retry="load()" /></template>
      </HqTable>
    </div>

    <template v-if="picked" #aside>
      <UiEndPanel :title="picked.name" :subtitle="picked.email" @close="picked = null">
        <template #avatar><UiAvatar :id="picked.id" :name="picked.name" /></template>
        <UiAlert v-if="picked.suspended" tone="danger" icon="ban">{{ t('actions.suspended') }}</UiAlert>
        <UiAlert v-else-if="detail ? detail.sign_in.locked : picked.locked" tone="danger" icon="lock">{{ t('users.lockedUntil', { when: when(detail?.sign_in.locked_until ?? picked.locked_until) }) }}</UiAlert>
        <UiButton size="sm" block :to="`/users/${picked.id}`">{{ t('users.openAccount') }}</UiButton>
        <p v-if="detailFailed" class="text-caption text-muted">{{ t('states.error.user') }}</p>
        <UiSkeletonRows v-else-if="!detail" shape="lines" :rows="6" />
        <template v-else>
          <UiEndPanelSection :title="t('users.signIn')">
            <HqFacts>
              <HqFact :label="t('users.email')"><UiChip :tone="detail.email_verified_at ? 'ok' : 'warn'">{{ detail.email_verified_at ? t('users.verifiedAt', { when: day(detail.email_verified_at, 'short') }) : t('users.unverified') }}</UiChip></HqFact>
              <HqFact :label="t('users.twoFactor')"><UiChip :tone="detail.two_factor ? 'ok' : 'warn'">{{ detail.two_factor ? t('workspace.on') : t('workspace.off') }}</UiChip></HqFact>
              <HqFact :label="t('users.sessions')" :value="num(detail.sessions.length + detail.tokens.length)" />
              <HqFact :label="t('users.lastActive')" :value="when(detail.last_active_at)" />
              <HqFact :label="t('users.joined')" :value="day(detail.created_at)" />
            </HqFacts>
          </UiEndPanelSection>
          <UiEndPanelSection :title="t('nav.workspaces')">
            <p v-if="!detail.workspaces.length" class="text-muted">{{ t('states.empty.userWorkspaces') }}</p>
            <ul v-else class="flex flex-col gap-2"><li v-for="x in detail.workspaces.slice(0, 5)" :key="x.id" class="flex items-center gap-2"><UiAvatar :id="x.id" :name="x.name" square size="xs" /><NuxtLink v-if="session.can('platform.workspaces.view')" :to="`/workspaces/${x.id}`" class="min-w-0 flex-1 truncate font-medium text-indigo hover:underline"><bdi>{{ x.name }}</bdi></NuxtLink><bdi v-else class="min-w-0 flex-1 truncate">{{ x.name }}</bdi><UiChip>{{ roleWord(x.role) }}</UiChip></li></ul>
          </UiEndPanelSection>
          <UiEndPanelSection v-if="actions.length" :title="t('users.quick')"><UserActions :actions="actions" @act="(a) => act(a, detail!)" /></UiEndPanelSection>
        </template>
      </UiEndPanel>
    </template>
    <ActionDialog v-if="dialog" v-bind="dialog" :explain="explain" @close="dialog = null" @done="dialog = null" @stale="load()" />
  </UiFrame>
</template>
