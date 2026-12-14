<script setup lang="ts">
/** Who is signed in: language, settings, sign out. An entry at the bottom of the desktop rail (the menu opens upwards). */
const props = withDefaults(defineProps<{ wide?: boolean }>(), { wide: false })
const session = useSessionStore()
const { t, locale, locales, setLocale } = useI18n()

const other = computed(() => locales.value.find((l) => l.code !== locale.value))
// The accessible name starts with what is shown (the user's name when the rail is wide), then says what it is.
const shown = computed(() => (props.wide ? (session.user?.name ?? t('nav.account')) : t('nav.account')))
const row = 'flex min-h-11 w-full items-center gap-3 rounded-control px-3 py-2 text-start focus:outline-none'
</script>

<template>
  <UiMenu :label="t('shell.account')" placement="side-up" width="w-64">
    <template #trigger="{ toggle, attrs }">
      <AppRailItem v-bind="attrs" :label="shown" :wide="props.wide" :aria-label="`${shown} · ${t('shell.account')}`" @click="toggle">
        <UiAvatar :id="session.user?.id" :name="session.user?.name ?? '?'" size="sm" />
      </AppRailItem>
    </template>
    <template #default="{ close }">
      <div class="border-b border-line px-3 pt-2 pb-3">
        <p class="truncate font-semibold">{{ session.user?.name }}</p>
        <p class="truncate text-sm text-muted" dir="ltr">{{ session.user?.email }}</p>
      </div>
      <div class="pt-1.5">
        <button v-if="other" type="button" role="menuitem" :class="row" class="hover:bg-paper focus:bg-paper" @click="setLocale(other.code)">
          <UiIcon name="globe" :size="18" class="text-muted" />
          <span :lang="other.code">{{ other.name }}</span>
        </button>
        <NuxtLink to="/settings" role="menuitem" :class="row" class="hover:bg-paper focus:bg-paper" @click="close(false)">
          <UiIcon name="settings" :size="18" class="text-muted" />{{ t('nav.settings') }}
        </NuxtLink>
        <button type="button" role="menuitem" :class="row" class="text-danger hover:bg-danger-bg focus:bg-danger-bg" @click="session.signOut()">
          <UiIcon name="logout" :size="18" />{{ t('auth.signOut') }}
        </button>
      </div>
    </template>
  </UiMenu>
</template>
