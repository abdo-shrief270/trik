<script setup lang="ts">
/**
 * /settings: on a phone the settings menu (X4); from `md`, where the sections are the side panel, it leads to the
 * profile. Older links to `/settings?section=account` lead there too.
 */
const { t } = useI18n()
const route = useRoute()
const tablet = useMediaQuery(FRAME_QUERY.tablet)
useHead({ title: () => `${t('nav.settings')} · ${t('brand.name')}` })
const menu = computed(() => !tablet.value && route.query.section !== 'account')
watch(menu, (show) => { if (!show) void navigateTo('/settings/profile', { replace: true }) }, { immediate: true })
</script>

<template>
  <UiFrame>
    <SettingsMenu v-if="menu" />
  </UiFrame>
</template>
