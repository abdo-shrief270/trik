<script setup lang="ts">
/** The staff shell: a different colour from the seller app on purpose, so nobody mistakes one for the other. */
const { t, locale, setLocale } = useI18n()
const route = useRoute()
const session = useAdminSession()

const nav = computed(() => [
  { to: '/', label: t('nav.overview'), show: true },
  { to: '/desk', label: t('nav.desk'), show: session.can('platform.desk.view') },
  { to: '/workspaces', label: t('nav.workspaces'), show: session.can('platform.workspaces.view') },
  { to: '/users', label: t('nav.users'), show: session.can('platform.users.view') },
  { to: '/health', label: t('nav.health'), show: session.can('platform.maintenance.manage') },
  { to: '/operations', label: t('nav.operations'), show: session.can('platform.maintenance.manage') },
  { to: '/announcements', label: t('nav.announcements'), show: session.can('platform.maintenance.manage') },
  { to: '/status', label: t('nav.status'), show: session.can('platform.maintenance.manage') },
  { to: '/deletions', label: t('nav.deletions'), show: session.can('platform.deletions.request') },
  { to: '/audit', label: t('nav.audit'), show: session.can('platform.audit.view') },
  { to: '/lab', label: t('nav.lab'), show: session.can('platform.lab.run') },
  { to: '/staff', label: t('nav.staff'), show: session.can('platform.staff.view') },
].filter((i) => i.show))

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
    await navigateTo('/sign-in')
  }
}
</script>

<template>
  <div class="flex min-h-dvh">
    <aside class="on-dark flex w-60 shrink-0 flex-col bg-ink-3 px-4 py-6 text-white" :aria-label="t('nav.main')">
      <div class="flex items-center gap-2 px-2" dir="ltr">
        <BrandMark tone="ink" :size="28" />
        <span class="font-display text-xl font-bold" lang="en">trik</span>
        <span class="ms-auto rounded-md bg-danger px-2 py-0.5 text-xs font-bold tracking-wide uppercase">{{ t('shell.staff') }}</span>
      </div>
      <nav class="mt-8 flex flex-col gap-1">
        <NuxtLink
          v-for="item in nav"
          :key="item.to"
          :to="item.to"
          :aria-current="navActive(route.path, item.to) ? 'page' : undefined"
          class="rounded-lg px-3 py-2 text-[15px] font-semibold transition-colors"
          :class="navActive(route.path, item.to) ? 'bg-white/10 text-white' : 'text-mist hover:bg-white/5 hover:text-white'"
        >
          {{ item.label }}
        </NuxtLink>
      </nav>
      <div class="mt-auto space-y-3 px-2 text-sm">
        <p class="truncate text-mist" :title="session.staff.value?.email">{{ session.staff.value?.name }} · {{ session.staff.value?.role ? t(`roles.${session.staff.value.role}`) : '' }}</p>
        <div class="flex items-center justify-between gap-2">
          <button type="button" class="text-mist hover:text-white" @click="setLocale(locale === 'ar' ? 'en' : 'ar')">{{ locale === 'ar' ? 'English' : 'العربية' }}</button>
          <UiButton variant="light" size="sm" :loading="signingOut" @click="signOut">{{ t('shell.signOut') }}</UiButton>
        </div>
      </div>
    </aside>
    <main id="main" class="min-w-0 flex-1 bg-paper">
      <slot />
    </main>
    <StepUpDialog />
  </div>
</template>
