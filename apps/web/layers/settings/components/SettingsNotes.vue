<script setup lang="ts">
/**
 * A short "How it works" card beside a settings page: up to a few numbered lines and the guide.
 *
 *   <SettingsNotes :title="t('…')" :items="[t('…1'), t('…2')]" :href="helpUrl('billing', locale)" />
 */
defineProps<{ title: string; items: string[]; href?: string }>()
const { t } = useI18n()
</script>

<template>
  <SettingsCard :title="title" padded>
    <ol class="flex flex-col gap-2.5">
      <li v-for="(item, i) in items" :key="i" class="flex gap-2.5 text-caption text-soft">
        <span class="grid size-5 shrink-0 place-items-center rounded-pill bg-indigo-soft font-semibold text-indigo-strong" aria-hidden="true">{{ i + 1 }}</span>
        <span class="min-w-0">{{ item }}</span>
      </li>
    </ol>
    <a v-if="href" :href="href" target="_blank" rel="noopener" class="mt-3 inline-flex items-center gap-1 text-caption text-indigo hover:underline">
      {{ t('settingsUi.guide') }}<UiIcon name="externalLink" :size="12" />
    </a>
  </SettingsCard>
</template>
