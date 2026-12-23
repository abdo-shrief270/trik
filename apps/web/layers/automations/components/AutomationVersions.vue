<script setup lang="ts">
import type { components } from '~/types/api'
import type { AutomationDetail } from '../utils/automations'

/** The published versions, newest first; an older one can be published again as a new version (W42). */
type Version = components['schemas']['AutomationVersion']
defineProps<{ automation: AutomationDetail; versions: Version[] | null; failed: boolean; restoring: number | null; editable: boolean }>()
const emit = defineEmits<{ restore: [v: Version]; retry: [] }>()
const { t, locale } = useI18n()
const { timeZone } = useWorkspaceSettings()
const { personName } = useAutomationText()
const all = ref(false)
</script>

<template>
  <section class="rounded-card border border-line bg-surface" aria-labelledby="automation-versions">
    <header class="flex items-center justify-between gap-3 px-4 py-3">
      <h2 id="automation-versions" class="text-title font-semibold">{{ t('automations.versions.title') }}</h2>
      <UiChip v-if="automation.published_version" :tone="automation.draft_changed ? 'warn' : 'mute'">{{ t(automation.draft_changed ? 'automations.unpublished' : 'automations.versions.same') }}</UiChip>
    </header>
    <UiErrorState v-if="failed" compact class="px-4 pb-4" :message="t('automations.versions.failed')" @retry="emit('retry')" />
    <UiSkeletonRows v-else-if="!versions" class="px-4 pb-4" shape="lines" :rows="3" />
    <p v-else-if="!versions.length" class="px-4 pb-4 text-muted">{{ t('automations.versions.none') }}</p>
    <template v-else>
      <ul class="border-t border-line">
        <li v-for="v in all ? versions : versions.slice(0, 6)" :key="v.id" class="flex items-center gap-3 border-b border-line-soft px-4 py-2">
          <strong class="w-9 shrink-0 font-semibold" dir="ltr">v{{ v.version }}</strong>
          <span class="min-w-0 flex-1"><span class="block">{{ formatDateTime(v.published_at, locale, timeZone) }}</span><span v-if="personName(v.published_by)" class="block truncate text-caption text-muted"><bdi>{{ personName(v.published_by) }}</bdi></span></span>
          <UiChip v-if="v.version === automation.published_version" :tone="automation.status === 'active' ? 'ok' : 'mute'">{{ t(automation.status === 'active' ? 'automations.versions.live' : 'automations.versions.last') }}</UiChip>
          <UiButton v-else-if="editable" variant="secondary" size="sm" :loading="restoring === v.version" :disabled="restoring !== null" :aria-label="t('automations.versions.restoreOf', { v: `v${v.version}` })" @click="emit('restore', v)">{{ t('automations.versions.restore') }}</UiButton>
        </li>
      </ul>
      <div class="px-4 py-3 text-caption text-muted">
        <button v-if="versions.length > 6 && !all" type="button" class="relative mb-1.5 block text-indigo hit-44 hover:underline" @click="all = true">{{ t('automations.versions.all', { n: formatNumber(versions.length, locale) }) }}</button>
        {{ t('automations.versions.note') }}
      </div>
    </template>
  </section>
</template>
