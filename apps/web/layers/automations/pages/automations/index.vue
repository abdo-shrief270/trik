<script setup lang="ts">
import type { SideItem } from '../../../ui/components/UiSideGroup.vue'
import { archivedAutomations, type AutomationNumbers } from '../../composables/useAutomations'
import { AUTOMATION_STATUSES, isAutomationStatus, reorder, type Automation } from '../../utils/automations'

/**
 * Automations (W41) and the recipe library; for someone it was just turned on for, the tip and "What's new" (W61). The
 * filter is in the address: `?status=` for the list, `?recipes=<category>` for the library.
 */
const { t, te, locale } = useI18n()
const route = useRoute()
const session = useSessionStore()
const toast = useToast()
const { can, loaded: permsLoaded } = usePermissions()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const intro = useFeatureIntro('automations')
useHead({ title: () => `${t('automations.title')} · ${t('brand.name')}` })

const { list, status, error, allowed, refresh, put } = useAutomations()
const { recipes } = useRecipes()
const { busy, pause, resume, archive } = useAutomationActions(put)
const mayEdit = computed(() => can('automations.automations.manage'))

const state = computed(() => (isAutomationStatus(route.query.status) ? route.query.status : 'all'))
const recipeView = computed(() => (typeof route.query.recipes === 'string' ? route.query.recipes : null))
const search = ref('')

// archived ones are asked for only when they are looked at
const { data: archived, status: archivedStatus, error: archivedError, refresh: refreshArchived } = useAsyncData(
  () => `automations-archived:${session.workspaceId}`,
  async () => (session.workspaceId && allowed.value && state.value === 'archived' ? archivedAutomations() : []),
  { watch: [() => session.workspaceId, state, allowed], default: () => [] as Automation[] },
)
const rows = computed(() => {
  const q = search.value.trim().toLowerCase()
  const from = state.value === 'archived' ? archived.value : state.value === 'all' ? list.value : list.value.filter((a) => a.status === state.value)
  return q ? from.filter((a) => a.name.toLowerCase().includes(q)) : from
})
const waiting = computed(() => (state.value === 'archived' ? archivedStatus.value : status.value) === 'pending' && !rows.value.length)
const lost = computed(() => (state.value === 'archived' ? archivedError.value : error.value))
const first = computed(() => status.value === 'success' && allowed.value && !list.value.length && state.value === 'all' && !recipeView.value)

// ---- the numbers of the last days, all in one answer -----------------------------------------------------------------
const PERIODS = [7, 30, 90] as const
const days = ref<(typeof PERIODS)[number]>(30)
const { data: numbers } = useAsyncData(
  () => `automations-summary:${session.workspaceId}:${days.value}`,
  async (): Promise<Record<string, AutomationNumbers> | null> => {
    if (!session.workspaceId || !allowed.value) return null
    try {
      return Object.fromEntries(((await call(useApi().GET('/automations/summary', { params: { ...inWorkspace(), query: { days: days.value } } }))).data ?? []).map((n) => [n.automation_id, n]))
    } catch {
      return null // the list works without them: dashes, never a zero that isn't true
    }
  },
  { watch: [() => session.workspaceId, allowed, days], default: () => null },
)

// ---- the order they answer in ----------------------------------------------------------------------------------------
const movable = computed(() => state.value === 'all' && !search.value.trim() && list.value.length > 1)
let moving = false
async function move(from: number, to: number) {
  if (moving) return
  const patches = reorder(list.value, from, to)
  if (!patches.length) return
  moving = true
  const before = list.value
  const next = [...before]
  const [row] = next.splice(from, 1)
  next.splice(to, 0, row!)
  list.value = next.map((a) => ({ ...a, priority: patches.find((p) => p.id === a.id)?.priority ?? a.priority }))
  try {
    for (const p of patches) await call(useApi().PATCH('/automations/{automation}', { params: { ...inWorkspace(), path: { automation: p.id } }, body: { priority: p.priority } }))
    toast.success(t('automations.move.saved'))
  } catch (e) {
    list.value = before
    toast.error(t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
    void refresh() // some may have been saved: show the order as it is
  } finally {
    moving = false
  }
}
const toggle = (a: Automation, on: boolean) => void (on ? resume(a) : pause(a))

// ---- the side panel --------------------------------------------------------------------------------------------------
const count = (s: string) => (status.value === 'success' ? (s === 'all' ? list.value.length : list.value.filter((a) => a.status === s).length) : null)
const groups = computed<SideItem[]>(() => ['all', ...AUTOMATION_STATUSES].map((s) => ({
  key: s, label: t(s === 'all' ? 'campaigns.filter.all' : `automations.status.${s}`), count: s === 'archived' ? null : count(s), active: !recipeView.value && state.value === s, to: { path: '/automations', query: s === 'all' ? {} : { status: s } },
})))
const library = computed<SideItem[]>(() => {
  const all = recipes.value ?? []
  return ['all', ...new Set(all.map((r) => r.category))].map((c) => ({
    key: c, label: c === 'all' ? t('automations.recipes.all') : te(`automations.recipes.category.${c}`) ? t(`automations.recipes.category.${c}`) : c, count: recipes.value ? (c === 'all' ? all.length : all.filter((r) => r.category === c).length) : null,
    active: recipeView.value === c, to: { path: '/automations', query: { recipes: c } },
  }))
})
const DOT: Record<string, string> = { active: 'bg-success', paused: 'bg-warning', draft: 'bg-line-strong' }
const adding = ref(false)
const chips = computed(() => [{ id: 'all', label: t('campaigns.filter.all') }, ...AUTOMATION_STATUSES.map((s) => ({ id: s, label: t(`automations.status.${s}`) }))])
const chip = computed<string | string[] | undefined>({ get: () => state.value, set: (v) => void navigateTo({ path: '/automations', query: typeof v === 'string' && v !== 'all' ? { status: v } : {} }, { replace: true }) })
</script>

<template>
  <UiFrame :title="t('automations.title')" :aside-label="t('featurePage.whatsNew.title')">
    <template #side>
      <UiButton v-if="mayEdit" block :disabled="session.suspended" @click="adding = true"><UiIcon name="plus" :size="16" />{{ t('automations.new.action') }}</UiButton>
      <div class="mt-3.5">
        <UiSideGroup :title="t('automations.title')" :items="groups" collapsible>
          <template #item="{ item }"><span v-if="DOT[item.key]" class="size-2 shrink-0 rounded-pill" :class="DOT[item.key]" aria-hidden="true" /></template>
        </UiSideGroup>
        <UiSideGroup :title="t('automations.recipes.title')" :items="library" collapsible />
      </div>
    </template>
    <template #topbar>
      <span class="text-caption text-muted max-desk:hidden">{{ t('automations.sub') }}</span>
      <FeatureBadge feature="automations" />
      <div class="ms-auto flex items-center gap-2">
        <UiMenu v-if="list.length && !recipeView" :label="t('campaigns.period.label')" placement="end" width="w-44">
          <template #trigger="{ toggle: open, attrs }"><UiFilterChip icon="calendar" :label="t('automations.lastDays', { n: formatNumber(days, locale) })" v-bind="attrs" @click="open" /></template>
          <template #default="{ close }"><UiMenuItem v-for="p in PERIODS" :key="p" :checked="p === days" @click="close(); days = p">{{ t('automations.lastDays', { n: formatNumber(p, locale) }) }}</UiMenuItem></template>
        </UiMenu>
        <UiSearchField v-if="tablet && list.length && !recipeView" v-model="search" :label="t('automations.search')" :placeholder="t('automations.search')" class="w-full md:w-60" />
        <UiButton v-if="mayEdit" icon="plus" :label="t('automations.new.action')" class="md:hidden" :disabled="session.suspended" @click="adding = true" />
      </div>
    </template>

    <div class="flex flex-col gap-4 px-gutter py-4">
      <FeatureNewTip v-if="intro.tip.value" feature="automations" @done="intro.gotIt()" />
      <UiProblemState v-if="permsLoaded && !can('automations.automations.view')" kind="permission" />
      <template v-else>
        <template v-if="recipeView"><AutomationRecipes :category="recipeView === 'all' ? null : recipeView" /></template>
        <AutomationRecipes v-else-if="first" table />
        <template v-else>
          <UiSearchField v-if="!tablet && list.length > 5" v-model="search" :label="t('automations.search')" :placeholder="t('automations.search')" class="w-full md:w-72" />
          <UiFilterChips v-if="!tablet" v-model="chip" :label="t('automations.col.status')" :chips="chips" />
          <UiAlert v-if="movable">{{ t(tablet ? 'automations.move.hint' : 'automations.move.hintPhone') }}</UiAlert>
          <UiErrorState v-if="lost" :message="t(lost.cause instanceof ApiError ? problemMessageKey(lost.cause.problem) : 'errors.generic')" support-to="/support" @retry="state === 'archived' ? refreshArchived() : refresh()" />
          <div v-else-if="waiting" class="rounded-card border border-line p-4"><UiSkeletonRows shape="table" :rows="5" /></div>
          <UiEmptyState v-else-if="!rows.length" variant="filtered" :title="t('automations.empty.filtered')" :body="t('automations.empty.filteredBody')">
            <UiButton to="/automations" variant="secondary" size="sm" @click="search = ''">{{ t('ui.filters.clear') }}</UiButton>
          </UiEmptyState>
          <AutomationTable v-else :rows="rows" :numbers="numbers" :busy="busy" :movable="movable" :phone="!tablet" @toggle="toggle" @archive="archive" @move="move" />
          <AutomationRecipes v-if="state === 'all' && !search && !lost" />
        </template>
        <FeatureWhatsNew v-if="!tablet && intro.panel.value" card feature="automations" :items="intro.items.value" />
        <FeatureNote feature="automations" />
      </template>
    </div>
    <AutomationNew v-model="adding" />

    <template v-if="tablet && intro.panel.value" #aside>
      <FeatureWhatsNew feature="automations" :items="intro.items.value" @close="intro.closePanel()">
        <UiButton size="sm" :to="{ path: '/automations', query: { recipes: 'all' } }">{{ t('automations.recipes.see') }}</UiButton>
      </FeatureWhatsNew>
    </template>
  </UiFrame>
</template>
