<script setup lang="ts">
/**
 * The HQ side panel, shared by the desktop column and the drawer (tablet and phone): the name with the red Staff
 * tag, the three groups (only what the staff member's `platform.*` permissions allow: the API checks again anyway),
 * and who is signed in, the language, the theme and sign-out at the bottom. `navigate` fires when a link is
 * followed (the drawer closes on it). The navigation is named with `aria-label` and its groups are labelled
 * lists, not headings: the panel comes first in the page, and no heading may come before the page's `h1`.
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
  <div class="flex h-full flex-col border-e border-line bg-surface-page text-ink">
    <div class="flex h-topbar shrink-0 items-center gap-2 px-4">
      <span class="font-display text-title font-semibold">{{ t('shell.name') }}</span>
      <span class="ms-auto rounded-chip bg-danger px-1.5 text-micro leading-5 font-bold tracking-wide text-white uppercase">{{ t('shell.staff') }}</span>
      <slot name="close" />
    </div>
    <nav class="min-h-0 flex-1 overflow-y-auto px-2.5 pb-4" :aria-label="t('nav.main')">
      <div v-for="g in groups" :key="g.id" class="mt-3.5 first:mt-0">
        <p :id="`${labelId}-${g.id}`" class="px-2 pb-1 text-xs font-semibold text-muted">{{ t(`nav.groups.${g.id}`) }}</p>
        <ul class="flex flex-col gap-px" :aria-labelledby="`${labelId}-${g.id}`">
          <li v-for="item in g.items" :key="item.to">
            <NuxtLink
              :to="item.to"
              :aria-current="navActive(route.path, item.to) ? 'page' : undefined"
              class="flex min-h-[31px] items-center gap-2 rounded-control px-2 py-[5px] transition-colors duration-fast max-md:min-h-11"
              :class="navActive(route.path, item.to) ? 'bg-indigo-soft font-semibold text-indigo-strong' : 'text-ink hover:bg-surface-hover'"
              @click="emit('navigate')"
            >
              <UiIcon :name="item.icon" :size="15" class="shrink-0" />
              <span class="min-w-0 truncate">{{ t(`nav.${item.key}`) }}</span>
            </NuxtLink>
          </li>
        </ul>
      </div>
    </nav>
    <div class="shrink-0 space-y-2.5 border-t border-line px-4 py-3">
      <p class="min-w-0">
        <span class="block truncate font-semibold">{{ session.staff.value?.name }}</span>
        <span class="block truncate text-caption text-muted">{{ session.staff.value?.role ? t(`roles.${session.staff.value.role}`) : '' }}</span>
      </p>
      <UiThemePicker compact block />
      <div class="flex items-center justify-between gap-2">
        <button
          type="button" class="relative inline-flex items-center gap-1.5 rounded-control text-caption font-medium text-muted hit-44 hover:text-ink"
          :lang="locale === 'ar' ? 'en' : 'ar'" @click="setLocale(locale === 'ar' ? 'en' : 'ar')"
        >
          <UiIcon name="globe" :size="14" />{{ locale === 'ar' ? 'English' : 'العربية' }}
        </button>
        <UiButton variant="secondary" size="sm" :loading="signingOut" @click="signOut">{{ t('shell.signOut') }}</UiButton>
      </div>
    </div>
  </div>
</template>
