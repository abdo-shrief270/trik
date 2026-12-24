<script setup lang="ts">
/**
 * The frame of every settings page (S1 to S33), on UiFrame: the sections in the side panel, the page's name and
 * one line about it in the top bar, the save bar, and the page's cards in one column.
 *
 *   <SettingsFrame :subtitle="t('risk.sub')" :dirty="form.changes.value" :saving="saving" @save="save" @discard="form.reset()">
 *     <template #actions><UiButton size="sm" variant="secondary">…</UiButton></template>
 *     <SettingsCard :title="…"> <SettingsRow :label="…" :hint="…"> …control… </SettingsRow> </SettingsCard>
 *     <template #aside> <SettingsCard …/> </template>
 *   </SettingsFrame>
 *
 * - `title`: the page's one `h1` (default: the section's name from the menu). Cards start at `h2`.
 * - `dirty` (a count) turns the save bar on: "N unsaved changes", Discard and Save in the top bar, and pinned at
 *   the bottom on a phone. While it is above 0, leaving the page asks first. A page that saves each change at once
 *   passes nothing.
 *   While `saving`, the page takes no input: what is typed then would be neither sent nor kept.
 * - `#aside`: cards beside the page from 1200 px, and below it on narrower screens (they explain, they are not a
 *   picked row). With `panel` it is a real end panel instead (an invoice's lines): it folds into a drawer or sheet,
 *   opened through `v-model:aside-open`.
 * - `#tabs`: a SettingsJump (the sections of a long page) or UiTabs, under the top bar.
 * - `back`: where the phone's back arrow leads (default: the settings menu; a page below a section names its parent).
 *   With `back-label` the parent's name also shows before the title on wider screens.
 * - `wide`: tables that need the full width.
 * - `feature` (one, or several where any is enough) and `permission`: the page of a section that is not on in this
 *   workspace, or that this role may not open, explains itself instead of drawing the slot (hidden, locked with
 *   "See plans", coming soon, no permission). A courtesy: the API refuses too, and pages still handle its 404.
 * - On a phone there is no side panel: `/settings` is the menu (X4), and each page has a back arrow to it.
 */
const props = withDefaults(defineProps<{
  title?: string
  subtitle?: string
  dirty?: number
  saving?: boolean
  /** Save is offered but cannot run yet (an invalid field): the button is disabled. */
  invalid?: boolean
  saveLabel?: string
  panel?: boolean
  asideLabel?: string
  back?: string
  /** The page above this one (a sub-page): its name before the title, linking to `back`. */
  backLabel?: string
  wide?: boolean
  feature?: ShellFeature | readonly ShellFeature[]
  permission?: string
}>(), { feature: undefined, permission: undefined, title: undefined, subtitle: undefined, dirty: undefined, saving: false, invalid: false, saveLabel: undefined, panel: false, asideLabel: undefined, back: '/settings', backLabel: undefined, wide: false })
const emit = defineEmits<{ save: []; discard: [] }>()
const asideOpen = defineModel<boolean>('asideOpen', { default: false })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
const desk = useMediaQuery(FRAME_QUERY.desk)

const section = computed(() => settingsSection(route.path))
const group = computed(() => SETTINGS_NAV.find((g) => g.items.some((i) => i.id === section.value))?.id)
const heading = computed(() => props.title ?? (section.value ? t(`settingsNav.${section.value}`) : t('nav.settings')))
// the phone's second line: whose settings these are
const context = computed(() => [session.workspace?.name, group.value ? t(`settingsNav.groups.${group.value}`) : ''].filter(Boolean).join(' · '))
const { can } = usePermissions()
const features = useFeatures()
/** Why the page cannot be used, or null. Until the features have loaded nothing is blocked (the page's own request decides). */
const blocked = computed<'permission' | 'locked' | 'soon' | 'hidden' | null>(() => {
  if (props.permission && !can(props.permission)) return 'permission'
  const list = props.feature === undefined ? [] : typeof props.feature === 'string' ? [props.feature] : props.feature
  if (!list.length || !features.loaded.value || list.some((f) => features.enabled(f))) return null
  const views = list.map((f) => features.view(f))
  return views.includes('locked') ? 'locked' : views.includes('coming_soon') ? 'soon' : 'hidden'
})
/** The feature the blocked page is about: what "tell me" and "ask the owner" name. */
const asked = computed(() => [props.feature ?? []].flat().find((f) => ['locked', 'coming_soon'].includes(features.view(f))) ?? null)
const { busy, told, asked: ownerAsked, tellMe, askOwner } = useFeatureRequests(() => asked.value ?? '')
const savable = computed(() => props.dirty !== undefined && !blocked.value)
const held = inject(DIRTY_PANEL, null)
useUnsavedGuard(() => (props.dirty ?? 0) > 0) // also while it saves: the save may fail
</script>

<template>
  <UiFrame v-model:aside-open="asideOpen" :side-label="t('settingsNav.label')" :aside-label="asideLabel" :aside-held="held?.dirty.value ?? false" @aside-dismiss="held?.dismiss()">
    <template v-if="tablet" #side><SettingsSide /></template>
    <template #topbar>
      <NuxtLink v-if="!tablet" :to="back" class="relative -ms-1.5 grid size-8 shrink-0 place-items-center rounded-control text-indigo hit-44 hover:bg-surface-hover" :aria-label="t('settingsUi.back')">
        <UiIcon name="arrowStart" :size="18" />
      </NuxtLink>
      <NuxtLink v-if="backLabel" :to="back" class="flex shrink-0 items-center gap-1 text-muted hover:text-ink max-md:hidden"><UiIcon name="arrowStart" :size="14" />{{ backLabel }}<span aria-hidden="true" class="ms-1">/</span></NuxtLink>
      <div class="min-w-0 flex-1 md:flex md:items-baseline md:gap-2.5">
        <h1 class="truncate font-display md:shrink-0 text-h1 font-bold tracking-[-0.01em] max-md:text-h2">{{ heading }}</h1>
        <p class="min-w-0 truncate text-caption text-muted"><span class="max-md:hidden">{{ subtitle }}</span><span class="md:hidden">{{ context }}</span></p>
      </div>
      <div v-if="$slots.actions || savable" class="ms-auto flex shrink-0 items-center gap-2">
        <slot name="actions" />
        <template v-if="savable">
          <span role="status" class="max-md:hidden"><UiChip v-if="dirty" tone="warn">{{ t('settingsUi.unsaved', { n: dirty }, dirty!) }}</UiChip></span>
          <UiButton class="max-md:hidden" variant="secondary" :disabled="!dirty || saving" @click="emit('discard')">{{ t('settingsUi.discard') }}</UiButton>
          <UiButton class="max-md:hidden" :disabled="!dirty || invalid" :loading="saving" @click="emit('save')">{{ saveLabel ?? t('settingsUi.save') }}</UiButton>
        </template>
      </div>
    </template>

    <!-- the page's sections (SettingsJump), under the top bar -->
    <div v-if="$slots.tabs && !blocked" class="sticky top-0 z-sticky shrink-0 border-b border-line bg-surface px-gutter"><slot name="tabs" /></div>
    <div class="flex w-full flex-col gap-4 px-gutter py-5" :class="wide ? '' : 'max-w-5xl'" :inert="saving" data-settings-page>
      <UiProblemState v-if="blocked" :kind="blocked">
        <UiButton v-if="blocked === 'soon' && asked && !told" size="sm" variant="secondary" :loading="busy" @click="tellMe">{{ t('featuresPage.tell') }}</UiButton>
        <UiButton v-if="blocked === 'locked' && asked && !can('billing.subscription.view') && !ownerAsked" size="sm" :loading="busy" @click="askOwner">{{ t('featuresPage.ask') }}</UiButton>
        <UiButton v-if="blocked === 'locked' && can('billing.subscription.view') && features.enabled('billing')" to="/settings/billing" size="sm">{{ t('settingsUi.seePlans') }}</UiButton>
      </UiProblemState>
      <slot v-else />
      <!-- cards that explain: below the page until there is room beside it -->
      <div v-if="$slots.aside && !blocked && !panel && !desk" class="flex flex-col gap-4"><slot name="aside" /></div>
    </div>
    <UiBottomBar v-if="savable && dirty" phone-only :label="t('settingsUi.saveBar')">
      <template #note><span class="text-warning">{{ t('settingsUi.unsaved', { n: dirty }, dirty!) }}</span></template>
      <UiButton variant="secondary" :disabled="saving" @click="emit('discard')">{{ t('settingsUi.discard') }}</UiButton>
      <UiButton :disabled="invalid" :loading="saving" @click="emit('save')">{{ saveLabel ?? t('settingsUi.save') }}</UiButton>
    </UiBottomBar>

    <template v-if="$slots.aside && !blocked && (panel || desk)" #aside>
      <slot v-if="panel" name="aside" />
      <div v-else class="flex flex-col gap-4 p-3.5"><slot name="aside" /></div>
    </template>
  </UiFrame>
</template>
