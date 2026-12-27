<script setup lang="ts">
/**
 * The staff shell. The rail is ink (the seller app's is light) and the panel carries a red Staff tag, so nobody
 * mistakes one for the other. From `desk` (1200 px): the rail with the places staff open most, and the side panel with
 * every destination. On a tablet the rail stays and its first button opens the panel as a drawer; on a phone an ink top
 * bar does (menu, name, search, account). The drawer is a native <dialog> (useDialog): focus is trapped, Esc closes
 * it, and focus returns to the button. Pages are built on UiFrame and scroll inside it.
 */
const { t } = useI18n()
const route = useRoute()
const session = useAdminSession()
const drawer = ref(false)
const { dialog, onClose, onCancel, onBackdrop } = useDialog(drawer)
const rail = computed(() => railItems(session.can))
// a page this role may not open is not drawn at all: it asks the API for nothing
const barred = computed(() => { const needed = pagePermission(route.path); return needed !== null && !session.can(needed) })
const command = useHqCommand()
const { counts, load } = useHqCounts()
onMounted(() => load())
useHqLive()
// a link in the drawer was followed (or the route changed another way): close it
watch(() => route.fullPath, () => (drawer.value = false))
// the drawer is for narrow windows: if the window grows to where the panel is a column, close it
const desk = useDesk()
watch(desk, (on) => { if (on) drawer.value = false })
// UiFrame reports here; HQ's own panel is the navigation, so a frame brings no side head. A page on UiFrame scrolls
// inside the frame, so the shell takes exactly the window's height.
const frames = ref(0)
provide(UI_FRAME_HOST, { frames, sides: ref(0) })
// the page fades in and rises 6 px; the rail and the panel stay still
const main = ref<HTMLElement | null>(null)
usePageMotion(main, () => route.path)
</script>

<template>
  <div class="bg-surface md:flex md:[--ui-toast-inset:var(--trik-layout-rail)]" :class="frames ? 'flex h-dvh flex-col overflow-hidden md:flex-row' : 'min-h-dvh'">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-toast focus:rounded-control focus:bg-surface focus:px-4 focus:py-2 focus:font-semibold focus:text-ink focus:shadow-2">{{ t('shell.skip') }}</a>

    <UiRail :label="t('shell.rail')" tone="night" class="sticky top-0 !h-dvh max-md:hidden" data-test="hq-rail">
      <template #logo>
        <BrandMark tone="tile" :size="32" />
        <button type="button" class="mt-1 grid size-10 place-items-center rounded-control text-mist hover:bg-ink-2 hover:text-white desk:hidden" aria-haspopup="dialog" :aria-expanded="drawer" :aria-label="t('shell.openMenu')" @click="drawer = true"><UiIcon name="menu" :size="20" /></button>
      </template>
      <UiRailItem
        v-for="item in rail" :key="item.to" :to="item.to" :icon="item.icon" :label="t(`nav.${item.key}`)" :current="navActive(route.path, item.to)"
        :badge="item.count === 'desk' || item.count === 'alerts' ? (counts[item.count] ?? 0) : 0" :badge-label="t('shell.waiting')"
      />
      <template #bottom>
        <UiRailItem icon="search" :label="t('shell.search')" keys="Ctrl K" @click="command.open.value = true" />
        <li><HqAccountMenu /></li>
      </template>
    </UiRail>

    <aside class="sticky top-0 hidden h-dvh w-side shrink-0 desk:block" data-test="hq-sidebar">
      <HqNav label-id="hq-nav" />
    </aside>

    <div class="flex min-w-0 flex-1 flex-col" :class="frames ? 'min-h-0' : ''">
      <header class="on-dark sticky top-0 z-nav flex h-13 shrink-0 items-center gap-1 bg-night px-2 text-white md:hidden" data-test="hq-topbar">
        <button
          type="button" class="grid size-11 shrink-0 place-items-center rounded-control text-white hover:bg-ink-2"
          aria-haspopup="dialog" :aria-expanded="drawer" :aria-label="t('shell.openMenu')" data-test="hq-menu" @click="drawer = true"
        >
          <UiIcon name="menu" :size="20" />
        </button>
        <p class="font-display text-title font-semibold">{{ t('shell.name') }}</p>
        <span class="ms-1 shrink-0 rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold">{{ t('shell.staff') }}</span>
        <button type="button" class="ms-auto grid size-11 shrink-0 place-items-center rounded-control hover:bg-ink-2" :aria-label="t('shell.search')" @click="command.open.value = true"><UiIcon name="search" :size="18" /></button>
        <HqAccountMenu phone class="text-ink" />
      </header>
      <HqStrip v-if="liveAway" tone="neutral" icon="offline" data-test="hq-live-away">{{ t('shell.liveAway') }}</HqStrip>
      <main id="main" ref="main" tabindex="-1" class="flex min-w-0 flex-1 flex-col outline-none" :class="frames ? 'min-h-0' : ''">
        <UiFrame v-if="barred" :title="t(`nav.${navKeyFor(route.path)}`)"><div class="px-gutter py-5"><UiProblemState kind="permission" :title="t('shell.noAccessTitle')" :body="t('shell.noAccessBody')"><UiButton to="/" variant="secondary">{{ t('nav.overview') }}</UiButton></UiProblemState></div></UiFrame>
        <slot v-else />
      </main>
    </div>

    <dialog
      ref="dialog" :aria-label="t('nav.main')" data-test="hq-drawer"
      class="ui-drawer-start m-0 h-dvh max-h-none w-80 max-w-[85vw] bg-transparent p-0 desk:hidden"
      @close="onClose" @cancel="onCancel" @click="onBackdrop"
    >
      <HqNav v-if="drawer" label-id="hq-drawer-nav" foot @navigate="drawer = false">
        <template #close>
          <button type="button" class="ms-1 grid size-9 shrink-0 place-items-center rounded-control text-muted hover:bg-surface-hover hover:text-ink" :aria-label="t('shell.closeMenu')" @click="drawer = false">
            <UiIcon name="x" :size="18" />
          </button>
        </template>
      </HqNav>
    </dialog>
    <HqAccess />
    <HqCommandBar />
    <StepUpDialog />
  </div>
</template>
