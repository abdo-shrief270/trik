<script setup lang="ts">
import type { SideItem } from '../../ui/components/UiSideGroup.vue'

/**
 * The settings sections the member may open, as the side panel's groups (S1 to S33): You, Workspace, Channels,
 * Selling, Inbox, Control. A section of a feature that is locked or coming soon keeps its place with a mark.
 */
const { t } = useI18n()
const route = useRoute()
const groups = useSettingsNav()
const current = computed(() => settingsSection(route.path))
const items = (g: (typeof groups.value)[number]): SideItem[] =>
  g.items.map((i) => ({ key: i.id, label: t(`settingsNav.${i.id}`), to: i.to, icon: i.icon, active: current.value === i.id, mark: i.mark }))
</script>

<template>
  <nav :aria-label="t('settingsNav.label')">
    <UiSideGroup v-for="g in groups" :key="g.id" :title="t(`settingsNav.groups.${g.id}`)" :items="items(g)" collapsible />
  </nav>
</template>
