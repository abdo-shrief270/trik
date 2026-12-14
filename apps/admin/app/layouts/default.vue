<script setup lang="ts">
/**
 * The staff shell: a different colour from the seller app on purpose, so nobody mistakes one for the other.
 * From `lg` up a sticky full-height sidebar; below it a top bar (menu button, the page's section, the Staff tag) and
 * the same navigation in a drawer. The drawer is a native <dialog> (useDialog): focus is trapped, Esc closes it, and
 * focus returns to the menu button.
 */
const { t } = useI18n()
const route = useRoute()
const drawer = ref(false)
const { dialog, onClose, onCancel, onBackdrop } = useDialog(drawer)
const section = computed(() => {
  const key = navKeyFor(route.path)
  return key ? t(`nav.${key}`) : t('nav.main')
})
// a link in the drawer was followed (or the route changed another way): close it
watch(() => route.fullPath, () => (drawer.value = false))
// the drawer is a phone thing: if the window grows past `lg` while it is open, close it (the sidebar is back)
let wide: MediaQueryList | undefined
const onWide = (e: MediaQueryListEvent) => { if (e.matches) drawer.value = false }
onMounted(() => {
  wide = window.matchMedia('(min-width: 64rem)')
  wide.addEventListener('change', onWide)
})
onBeforeUnmount(() => wide?.removeEventListener('change', onWide))
</script>

<template>
  <div class="min-h-dvh bg-paper lg:flex">
    <a href="#main" class="sr-only focus:not-sr-only focus:fixed focus:start-3 focus:top-3 focus:z-toast focus:rounded-control focus:bg-surface focus:px-4 focus:py-2 focus:font-semibold focus:text-ink focus:shadow-2">{{ t('shell.skip') }}</a>

    <aside class="sticky top-0 hidden h-dvh w-64 shrink-0 lg:block" data-test="hq-sidebar">
      <HqNav label-id="hq-nav" />
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
      <header class="on-dark sticky top-0 z-nav flex h-14 shrink-0 items-center gap-2 bg-ink-3 ps-2 pe-4 text-white lg:hidden" data-test="hq-topbar">
        <button
          type="button" class="grid size-11 shrink-0 place-items-center rounded-control text-white hover:bg-white/10"
          aria-haspopup="dialog" :aria-expanded="drawer" :aria-label="t('shell.openMenu')" data-test="hq-menu" @click="drawer = true"
        >
          <UiIcon name="menu" :size="22" />
        </button>
        <p class="min-w-0 flex-1 truncate font-display text-title font-bold">{{ section }}</p>
        <span class="shrink-0 rounded-md bg-danger px-2 py-0.5 text-xs font-bold tracking-wide uppercase">{{ t('shell.staff') }}</span>
      </header>
      <main id="main" tabindex="-1" class="min-w-0 flex-1 outline-none">
        <slot />
      </main>
    </div>

    <dialog
      ref="dialog" aria-labelledby="hq-drawer-nav" data-test="hq-drawer"
      class="m-0 h-dvh max-h-none w-72 max-w-[85vw] bg-transparent p-0 backdrop:bg-ink/45 lg:hidden"
      @close="onClose" @cancel="onCancel" @click="onBackdrop"
    >
      <HqNav v-if="drawer" label-id="hq-drawer-nav" @navigate="drawer = false">
        <template #close>
          <button type="button" class="ms-1 grid size-11 shrink-0 place-items-center rounded-control text-white hover:bg-white/10" :aria-label="t('shell.closeMenu')" @click="drawer = false">
            <UiIcon name="x" :size="20" />
          </button>
        </template>
      </HqNav>
    </dialog>
    <StepUpDialog />
  </div>
</template>
