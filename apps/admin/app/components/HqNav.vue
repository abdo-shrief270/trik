<script setup lang="ts">
/**
 * The HQ navigation, shared by the desktop sidebar and the phone drawer: the brand row with the red Staff tag, the
 * three groups (only what the staff member's `platform.*` permissions allow: the API checks again anyway), and who is
 * signed in, the language switch and sign-out at the bottom. `navigate` fires when a link is followed (the drawer
 * closes on it). The navigation is named with `aria-label` and its groups are labelled lists, not headings: the
 * sidebar comes first in the page, and no heading may come before the page's `h1`.
 */
defineProps<{ labelId: string }>()
const emit = defineEmits<{ navigate: [] }>()
const { t, locale, setLocale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const groups = computed(() => navGroups(session.can))

const signingOut = ref(false)
async function signOut() {
  signingOut.value = true
  try {
    await adminCall(() => useAdminApi().DELETE('/admin/session'))
  } catch {
    // signed out either way
  } finally {
    session.clear()
    signingOut.value = false
    emit('navigate')
    await navigateTo('/sign-in')
  }
}
</script>

<template>
  <div class="on-dark flex h-full flex-col bg-ink-3 text-white">
    <div class="flex h-16 shrink-0 items-center gap-2 px-5" dir="ltr">
      <BrandMark tone="ink" :size="28" />
      <span class="font-display text-xl font-bold" lang="en">trik</span>
      <span class="ms-auto rounded-md bg-danger px-2 py-0.5 text-xs font-bold tracking-wide uppercase">{{ t('shell.staff') }}</span>
      <slot name="close" />
    </div>
    <nav class="min-h-0 flex-1 overflow-y-auto px-3 pb-4" :aria-label="t('nav.main')">
      <div v-for="g in groups" :key="g.id" class="mt-5 first:mt-2">
        <p :id="`${labelId}-${g.id}`" class="px-3 pb-1.5 text-xs font-semibold tracking-wide text-dusk uppercase">{{ t(`nav.groups.${g.id}`) }}</p>
        <ul class="flex flex-col gap-0.5" :aria-labelledby="`${labelId}-${g.id}`">
          <li v-for="item in g.items" :key="item.to">
            <NuxtLink
              :to="item.to"
              :aria-current="navActive(route.path, item.to) ? 'page' : undefined"
              class="flex min-h-11 items-center gap-3 rounded-control px-3 text-body font-semibold transition-colors duration-fast lg:min-h-10"
              :class="navActive(route.path, item.to) ? 'bg-white/10 text-white' : 'text-mist hover:bg-white/5 hover:text-white'"
              @click="emit('navigate')"
            >
              <UiIcon :name="item.icon" :size="18" class="shrink-0" />
              <span class="min-w-0 truncate">{{ t(`nav.${item.key}`) }}</span>
            </NuxtLink>
          </li>
        </ul>
      </div>
    </nav>
    <div class="shrink-0 space-y-3 border-t border-white/10 px-5 py-4 text-sm">
      <p class="min-w-0">
        <span class="block truncate font-semibold text-white">{{ session.staff.value?.name }}</span>
        <span class="block truncate text-mist">{{ session.staff.value?.role ? t(`roles.${session.staff.value.role}`) : '' }}</span>
      </p>
      <div class="flex items-center justify-between gap-2">
        <button
          type="button" class="relative inline-flex items-center gap-1.5 rounded-control font-semibold text-mist hit-44 hover:text-white"
          :lang="locale === 'ar' ? 'en' : 'ar'" @click="setLocale(locale === 'ar' ? 'en' : 'ar')"
        >
          <UiIcon name="globe" :size="16" />{{ locale === 'ar' ? 'English' : 'العربية' }}
        </button>
        <UiButton variant="light" size="sm" :loading="signingOut" @click="signOut">{{ t('shell.signOut') }}</UiButton>
      </div>
    </div>
  </div>
</template>
