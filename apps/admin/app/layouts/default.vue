<script setup lang="ts">
/**
 * The staff shell. The rail is ink (the seller app's is light) and the panel carries a red Staff tag, so nobody
 * mistakes one for the other. From `md`: the ink icon rail with the places staff open most. From `desk` (1200 px):
 * the side panel with every destination beside it. Below that the same panel opens from the menu button in the
 * top bar, as a drawer: a native <dialog> (useDialog), so focus is trapped, Esc closes it, and focus returns to
 * the button. A page built on UiFrame gets the frame's own top bar and end panel inside this shell.
 */
const { t } = useI18n()
const route = useRoute()
const session = useAdminSession()
const drawer = ref(false)
const { dialog, onClose, onCancel, onBackdrop } = useDialog(drawer)
const section = computed(() => {
  const key = navKeyFor(route.path)
  return key ? t(`nav.${key}`) : t('nav.main')
})
const rail = computed(() => railItems(session.can))
// a link in the drawer was followed (or the route changed another way): close it
watch(() => route.fullPath, () => (drawer.value = false))
// the drawer is for narrow windows: if the window grows to where the panel is a column, close it
const desk = useMediaQuery(FRAME_QUERY.desk)
watch(desk, (on) => { if (on) drawer.value = false })
// UiFrame reports here; HQ's own panel is the navigation, so a frame brings no side head. HQ's older pages scroll the
// window; a page on UiFrame scrolls inside the frame, so the shell then takes exactly the window's height.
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
      <template #logo><BrandMark tone="tile" :size="32" /></template>
      <UiRailItem v-for="item in rail" :key="item.to" :to="item.to" :icon="item.icon" :label="t(`nav.${item.key}`)" :current="navActive(route.path, item.to)" />
    </UiRail>

    <aside class="sticky top-0 hidden h-dvh w-side shrink-0 desk:block" data-test="hq-sidebar">
      <HqNav label-id="hq-nav" />
    </aside>

    <div class="flex min-w-0 flex-1 flex-col" :class="frames ? 'min-h-0' : ''">
      <header class="on-dark sticky top-0 z-nav flex h-13 shrink-0 items-center gap-2 bg-night ps-2 pe-4 text-white desk:hidden" data-test="hq-topbar">
        <button
          type="button" class="grid size-11 shrink-0 place-items-center rounded-control text-white hover:bg-ink-2"
          aria-haspopup="dialog" :aria-expanded="drawer" :aria-label="t('shell.openMenu')" data-test="hq-menu" @click="drawer = true"
        >
          <UiIcon name="menu" :size="20" />
        </button>
        <p class="min-w-0 flex-1 truncate font-display text-title font-semibold">{{ section }}</p>
        <span class="shrink-0 rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold tracking-wide uppercase">{{ t('shell.staff') }}</span>
      </header>
      <main id="main" ref="main" tabindex="-1" class="flex min-w-0 flex-1 flex-col outline-none" :class="frames ? 'min-h-0' : ''">
        <slot />
      </main>
    </div>

    <dialog
      ref="dialog" :aria-label="t('nav.main')" data-test="hq-drawer"
      class="ui-drawer-start m-0 h-dvh max-h-none w-72 max-w-[85vw] bg-transparent p-0 desk:hidden"
      @close="onClose" @cancel="onCancel" @click="onBackdrop"
    >
      <HqNav v-if="drawer" label-id="hq-drawer-nav" @navigate="drawer = false">
        <template #close>
          <button type="button" class="ms-1 grid size-9 shrink-0 place-items-center rounded-control text-muted hover:bg-surface-hover hover:text-ink" :aria-label="t('shell.closeMenu')" @click="drawer = false">
            <UiIcon name="x" :size="18" />
          </button>
        </template>
      </HqNav>
    </dialog>
    <StepUpDialog />
  </div>
</template>
