<script setup lang="ts">
import type { SideItem } from '../../layers/ui/components/UiSideGroup.vue'
import type { components } from '~/types/api'

/**
 * "We can't find this page", inside the app (C7): the address as opened, a search over orders and customers (where
 * the command bar's search is turned on), and the way back to today's work. Counts are the shell's own.
 */
type Found = components['schemas']['CommandSearchResult']
const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const session = useSessionStore()
const { can } = usePermissions()
const { enabled, optIn, view, isNew } = useFeatures()

// The address without its query: that may hold what someone typed, and it is going on screen.
const opened = computed(() => {
  let path = route.path
  try { path = decodeURIComponent(path) } catch { /* shown as it is */ }
  return `${window.location.host}${path}`
})
const nav = computed(() => shellNav(can, enabled, (f) => ({ view: view(f), isNew: isNew(f) })).rail.filter((i) => !i.mark || i.mark === 'new'))
const mine = computed(() => session.workspace?.badges?.assigned_to_me ?? 0)
const unread = computed(() => session.workspace?.badges?.unread ?? 0)
const places = computed<SideItem[]>(() => [
  ...nav.value.map((i) => ({ key: i.id, label: t(`nav.${navLabel(i)}`), icon: i.icon, to: i.to, count: i.id === 'inbox' ? unread.value : null })),
  { key: 'settings', label: t('nav.settings'), icon: 'settings' as const, to: '/settings' },
])
const has = (id: string) => nav.value.some((i) => i.id === id)
const work = computed(() => (['confirmations', 'inbox', 'orders'] as const).filter(has))
const ICON = { confirmations: 'confirm', inbox: 'chat', orders: 'orders' } as const

const canSearch = computed(() => optIn('command_bar') && (can('orders.orders.view') || can('contacts.contacts.view')))
const q = ref(guessFromPath(route.path))
const found = shallowRef<Found | null>(null)
const searched = ref('')
const failure = ref('')
const searching = ref(false)
async function search() {
  const text = toWesternDigits(q.value).trim()
  if (text.length < 2 || searching.value) return
  const workspace = session.workspaceId
  failure.value = ''
  searching.value = true
  try {
    const { data } = await call(useApi().GET('/search', { params: { ...inWorkspace(), query: { q: text, limit: 3 } } }))
    if (session.workspaceId !== workspace) return // switched meanwhile: these belong to the other one
    found.value = data
    searched.value = text
  } catch (e) {
    found.value = null
    failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    searching.value = false
  }
}
// a number in the address is looked up at once: "did you mean"
watch(canSearch, (yes) => { if (yes && q.value && !searched.value) void search() }, { immediate: true })
// what was found belongs to the workspace it was found in
watch(() => session.workspaceId, () => { found.value = null; searched.value = '' })
const results = computed(() => [
  ...(found.value?.orders ?? []).map((o) => ({ id: `o:${o.id}`, to: `/orders/${o.id}`, title: t('appNotFound.order', { number: orderTag(o.number) }), hint: [o.customer_name, formatMoney({ amount: o.total, currency: o.currency }, locale.value)].filter(Boolean).join(' · '), avatar: o.customer_name ?? '#' })),
  ...(found.value?.customers ?? []).map((c) => ({ id: `c:${c.id}`, to: `/contacts/${c.id}`, title: c.name ?? formatPhone(c.phone), hint: c.name ? formatPhone(c.phone) : '', avatar: c.name ?? '#' })),
])

const switching = ref(false)
const back = () => (window.history.state?.back ? router.back() : void navigateTo('/'))
const row = 'flex items-center gap-3 px-3.5 py-2.5 hover:bg-surface-hover max-md:min-h-14'
</script>

<template>
  <UiFrame :title="t('appNotFound.title')" :side-label="t('appNotFound.goTo')">
    <template #side><UiSideGroup :title="t('appNotFound.goTo')" :items="places" collapsible /></template>
    <template #topbar>
      <UiButton size="sm" variant="secondary" class="ms-auto max-md:hidden" @click="back">{{ t('appNotFound.back') }}</UiButton>
      <UiButton size="sm" to="/" class="max-md:hidden">{{ t('appNotFound.home') }}</UiButton>
    </template>

    <div class="max-w-[720px] px-gutter py-5 md:px-8 md:py-7">
      <h2 class="font-display text-h1 font-bold">{{ t('appNotFound.heading') }}</h2>
      <p class="mt-1 text-muted">{{ t('appNotFound.body') }}</p>
      <p class="mt-3 text-caption text-muted">{{ t('appNotFound.opened') }} <code class="ms-1 rounded-chip bg-surface-sunken px-1.5 py-0.5 font-mono break-all text-ink" dir="ltr">{{ opened }}</code></p>

      <form v-if="canSearch" class="mt-4 flex gap-2" role="search" @submit.prevent="search">
        <UiSearchField v-model="q" :label="t('appNotFound.search')" :placeholder="t('appNotFound.search')" class="min-w-0 flex-1" />
        <UiButton type="submit" variant="secondary" :loading="searching" class="max-md:h-11">{{ t('appNotFound.searchButton') }}</UiButton>
      </form>
      <UiAlert v-if="failure" tone="danger" live="assertive" class="mt-3">{{ failure }}</UiAlert>
      <p v-if="searched && !results.length" class="mt-3 text-muted" role="status">{{ t('appNotFound.none', { q: searched }) }}</p>
      <section v-if="results.length" class="mt-4 overflow-hidden rounded-card border border-line" aria-labelledby="nf-found">
        <h3 id="nf-found" class="border-b border-line bg-surface-page px-3.5 py-2 text-caption font-medium text-muted">{{ t('appNotFound.results') }}</h3>
        <ul class="divide-y divide-line-soft">
          <li v-for="r in results" :key="r.id">
            <NuxtLink :to="r.to" :class="row"><UiAvatar :name="r.avatar" size="sm" /><span class="min-w-0 flex-1 truncate"><strong class="font-semibold"><bdi>{{ r.title }}</bdi></strong><template v-if="r.hint"> · <bdi>{{ r.hint }}</bdi></template></span><UiIcon name="chevronRight" :size="16" class="text-muted" /></NuxtLink>
          </li>
        </ul>
      </section>

      <section v-if="work.length" class="mt-4 overflow-hidden rounded-card border border-line" aria-labelledby="nf-work">
        <h3 id="nf-work" class="border-b border-line bg-surface-page px-3.5 py-2 text-caption font-medium text-muted">{{ t('appNotFound.carryOn') }}</h3>
        <ul class="divide-y divide-line-soft">
          <li v-for="id in work" :key="id">
            <NuxtLink :to="id === 'inbox' ? '/inbox' : `/${id}`" :class="row">
              <UiIcon :name="ICON[id]" :size="18" class="text-muted" />
              <span class="min-w-0 flex-1"><span class="font-medium">{{ t(`nav.${id}`) }}</span> <span class="text-caption text-muted max-md:block">{{ t(`appNotFound.${id}`) }}</span></span>
              <UiChip v-if="id === 'inbox' && mine" tone="mute" class="tabular-nums">{{ formatNumber(mine, locale) }}</UiChip>
              <UiIcon name="chevronRight" :size="16" class="text-muted" />
            </NuxtLink>
          </li>
        </ul>
      </section>

      <p class="mt-4 text-caption text-muted">
        <template v-if="session.workspace">{{ t('appNotFound.where', { workspace: session.workspace.name ?? '' }) }}</template>{{ ' ' }}
        <i18n-t v-if="session.workspaces.length > 1" keypath="appNotFound.other" tag="span"><template #switch><button type="button" class="relative text-indigo hit-44 hover:underline" aria-haspopup="dialog" @click="switching = true">{{ t('appNotFound.switch') }}</button></template></i18n-t>
        {{ ' ' }}
        <i18n-t keypath="appNotFound.missing" tag="span"><template #support><NuxtLink :to="{ path: '/support', query: { from: route.path.slice(0, 200), new: '1' } }" class="relative text-indigo hit-44 hover:underline">{{ t('appNotFound.support') }}</NuxtLink></template></i18n-t>
      </p>
    </div>
    <UiBottomBar :label="t('appNotFound.title')" phone-only>
      <UiButton size="lg" variant="secondary" class="!flex-none" @click="back">{{ t('appNotFound.back') }}</UiButton>
      <UiButton size="lg" to="/">{{ t('appNotFound.home') }}</UiButton>
    </UiBottomBar>
    <UiModal v-model="switching" :title="t('shell.switchWorkspace')" size="sm"><WorkspaceList @picked="switching = false" /></UiModal>
  </UiFrame>
</template>
