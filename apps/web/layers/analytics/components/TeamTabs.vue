<script setup lang="ts">
import { teamPages, type TeamPage } from '../utils/tabs'

/** The pages under "Team": performance, live now, quality and targets. Buttons in a row on a desktop, one strip on a phone. */
defineProps<{ current: TeamPage }>()
const { t } = useI18n()
const { can } = usePermissions()
const { view, mark } = useFeatures()
const pages = computed(() => teamPages(can, view))
</script>

<template>
  <nav v-if="pages.length > 1" :aria-label="t('reports.team.label')" class="flex gap-1.5 max-md:w-full max-md:gap-0.5 max-md:rounded-control max-md:bg-surface-sunken max-md:p-0.5">
    <NuxtLink
      v-for="p in pages"
      :key="p.id"
      :to="p.to"
      :aria-current="current === p.id ? 'page' : undefined"
      class="relative inline-flex h-7 items-center justify-center gap-1.5 rounded-control border px-2.5 text-caption font-medium whitespace-nowrap transition-colors duration-fast hit-44 max-md:h-10 max-md:min-w-0 max-md:flex-auto max-md:border-transparent max-md:px-1.5"
      :class="current === p.id ? 'border-indigo-soft bg-indigo-soft text-indigo-strong max-md:bg-surface max-md:text-ink max-md:shadow-1' : 'border-outline bg-surface text-ink hover:bg-surface-hover max-md:bg-transparent max-md:text-muted'"
    >
      <span class="truncate">{{ t(`reports.team.${p.id}`) }}</span><UiFeatureMark v-if="p.id !== 'performance' && mark('supervision')" :state="mark('supervision')!" />
    </NuxtLink>
  </nav>
</template>
