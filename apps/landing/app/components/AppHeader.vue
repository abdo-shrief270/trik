<script setup lang="ts">
const { t, locale } = useI18n()
const localePath = useLocalePath()
const switchLocalePath = useSwitchLocalePath()
const route = useRoute()

const otherLocale = computed(() => (locale.value === 'ar' ? 'en' : 'ar'))

const open = ref(false)
watch(() => route.fullPath, () => (open.value = false))
const bodyLocked = useScrollLock(import.meta.client ? document.body : null)
watch(open, (v) => (bodyLocked.value = v))
// the page behind the open menu can't be reached with Tab, and Escape hands the keyboard back to the button
watch(open, (v) => { for (const el of document.querySelectorAll('main, footer')) el.toggleAttribute('inert', v) }, { flush: 'post' })
const toggle = useTemplateRef<HTMLButtonElement>('toggle')
onKeyStroke('Escape', () => {
  if (!open.value) return
  open.value = false
  toggle.value?.focus()
})
// the menu is a phone thing: close it when the window grows past it
const wide = useMediaQuery('(min-width: 768px)')
watch(wide, (v) => v && (open.value = false))

const links = computed(() => [
  { to: localePath('/features'), label: t('nav.features') },
  { to: localePath('/how-it-works'), label: t('nav.howItWorks') },
  { to: localePath('/pricing'), label: t('nav.pricing') },
  { to: localePath('/help'), label: t('nav.help') },
])
/** A section stays marked on the pages under it: Features on a feature's page, Help on a guide. */
const inSection = (to: string) => route.path === to || route.path.startsWith(`${to}/`)
</script>

<template>
  <header class="sticky top-0 z-nav border-b border-line bg-surface">
    <a href="#main" class="sr-only focus:not-sr-only focus:absolute focus:start-4 focus:top-3 focus:z-10 focus:rounded-control focus:bg-indigo focus:px-4 focus:py-2 focus:text-white">{{ t('nav.skip') }}</a>
    <nav class="wrap flex min-h-15 items-center gap-3.5 md:min-h-18 md:gap-7" :aria-label="t('nav.menu')">
      <!-- The mark sits left of the word in both languages (brand book, logo). -->
      <NuxtLink :to="localePath('/')" class="flex items-center gap-2.5 text-[21px] font-bold tracking-[-0.02em] text-text" dir="ltr">
        <BrandMark tone="tile" :size="32" />
        <span lang="en" class="font-sans">Trik</span>
      </NuxtLink>

      <div class="hidden gap-6 self-stretch text-[15px] md:flex">
        <NuxtLink
          v-for="l in links"
          :key="l.to"
          :to="l.to"
          class="flex items-center border-b-2 pt-0.5 transition-colors hover:text-text"
          :class="inSection(l.to) ? 'border-indigo font-semibold text-text' : 'border-transparent text-soft'"
        >
          {{ l.label }}
        </NuxtLink>
      </div>

      <div class="ms-auto flex items-center gap-1.5 md:gap-4">
        <NuxtLink
          :to="switchLocalePath(otherLocale)"
          :lang="otherLocale"
          class="flex min-h-11 items-center px-1.5 text-[15px] text-soft transition-colors hover:text-text"
          :class="otherLocale === 'ar' ? 'font-arabic' : 'font-sans'"
        >
          {{ t('nav.otherLanguage') }}
        </NuxtLink>
        <div class="hidden sm:block">
          <StartButton magnetic :chat="false" />
        </div>
        <button
          ref="toggle"
          type="button"
          class="-me-2.5 grid size-11 place-items-center rounded-control text-text md:hidden"
          :aria-expanded="open"
          aria-controls="mobile-menu"
          :aria-label="open ? t('nav.close') : t('nav.menu')"
          @click="open = !open"
        >
          <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
            <path :d="open ? 'M6 6l12 12' : 'M4 9h16'" />
            <path :d="open ? 'M18 6L6 18' : 'M4 15h16'" />
          </svg>
        </button>
      </div>
    </nav>

    <Transition
      enter-active-class="transition duration-base ease-out-expo"
      enter-from-class="opacity-0 -translate-y-2"
      leave-active-class="transition duration-fast"
      leave-to-class="opacity-0"
    >
      <div v-if="open" id="mobile-menu" class="fixed inset-x-0 top-15 bottom-0 overflow-y-auto border-t border-line bg-surface pb-10 md:hidden">
        <div class="wrap">
          <ul>
            <li v-for="l in links" :key="l.to" class="border-b border-line">
              <NuxtLink :to="l.to" class="flex min-h-14 items-center text-[19px] font-semibold" :class="inSection(l.to) ? 'text-indigo' : 'text-text'">{{ l.label }}</NuxtLink>
            </li>
          </ul>
          <StartButton size="lg" class="mt-6 w-full" />
        </div>
      </div>
    </Transition>
  </header>
</template>
