<script setup lang="ts">
import type { EditorSide } from '../utils/whatsappTemplates'

/** S9, beside the editor: the preview, the checks WhatsApp makes, and what each status means. */
defineProps<{ side: EditorSide }>()
const { t, locale } = useI18n()
const STATUSES = ['draft', 'pending', 'approved', 'rejected', 'paused'] as const
</script>

<template>
  <SettingsCard :title="t('whatsapp.manager.preview.title')" :description="t('whatsapp.manager.preview.sub')" padded><WaTemplatePreview :preview="side.preview" /></SettingsCard>
  <SettingsCard :title="t('settingsUi.whatsapp.before')" padded>
    <ul class="flex flex-col gap-2 text-caption" data-editor-checks>
      <li v-for="e in side.errors" :key="e" class="flex gap-2 text-danger"><UiIcon name="alert" :size="14" class="mt-0.5 shrink-0" />{{ e }}</li>
      <li v-for="w in side.warnings" :key="w" class="flex gap-2 text-warning" data-editor-warnings><UiIcon name="alert" :size="14" class="mt-0.5 shrink-0" />{{ w }}</li>
      <li v-if="!side.errors.length && !side.warnings.length" class="flex gap-2 text-success"><UiIcon name="check" :size="14" class="mt-0.5 shrink-0" />{{ t('whatsapp.manager.ready') }}</li>
    </ul>
  </SettingsCard>
  <SettingsCard :title="t('settingsUi.whatsapp.statuses')" padded>
    <SettingsFacts :facts="STATUSES.map((s) => ({ label: t(`whatsapp.manager.status.${s}`), value: t(`settingsUi.whatsapp.status.${s}`) }))" />
    <a :href="helpUrl('template-status', locale)" target="_blank" rel="noopener" class="mt-3 inline-flex items-center gap-1 text-caption text-indigo hover:underline">{{ t('settingsUi.whatsapp.howApproval') }}<UiIcon name="externalLink" :size="12" /></a>
  </SettingsCard>
</template>
