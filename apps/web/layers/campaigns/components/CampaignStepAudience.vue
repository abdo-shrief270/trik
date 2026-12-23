<script setup lang="ts">
/** Who receives a new campaign: everyone who may, or one segment of them; and how many that is now, counted by the API. */
const { t, locale } = useI18n()
const { can } = usePermissions()
const d = useCampaignDraftContext()
const { draft, preview, busy, dirty } = d
const { segments, available } = useSegments()
const num = (n: number) => formatNumber(n, locale.value)

// '' while "a segment" is picked and not which one: nothing is saved or sent until it is, so it never goes to everyone.
// null, not undefined, for everyone: a draft already saved with a segment has to lose it.
const kind = computed({ get: () => (typeof draft.segmentId === 'string' ? 'segment' : 'all'), set: (k: string) => (draft.segmentId = k === 'segment' ? draft.segmentId || '' : null) })
const segment = computed({ get: () => draft.segmentId ?? '', set: (id: string) => (draft.segmentId = id) })
const chosen = computed(() => segments.value.find((s) => s.id === draft.segmentId) ?? null)
const options = computed(() => [
  // a draft made with a segment this person can't see (or that was deleted) keeps it, and says so
  ...(draft.segmentId && !chosen.value ? [{ value: draft.segmentId, label: t('campaigns.who.segment') }] : []),
  ...segments.value.map((s) => ({ value: s.id, label: s.count === null ? s.name : `${s.name} (${num(s.count)})` })),
])
// the chosen template's kind at once, not the one last counted: it decides who may get it
const purpose = computed(() => d.category.value ?? 'marketing')
const stale = computed(() => busy.value || dirty.value)
</script>

<template>
  <CampaignSection id="audience" :n="2" :title="t('campaigns.wizard.step.audience')" :note="t('campaigns.compose.notes.audience')" :done="!!preview && !stale && preview.audience_count > 0">
    <div class="grid items-start gap-4 md:grid-cols-[minmax(0,1fr)_18.75rem]">
      <div class="min-w-0">
        <template v-if="(available && segments.length) || typeof draft.segmentId === 'string'">
          <UiSegmented v-model="kind" size="sm" :label="t('campaigns.wizard.audience.title')" :options="[{ value: 'all', label: t(`campaigns.who.${purpose}`) }, { value: 'segment', label: t('campaigns.compose.aSegment') }]" />
          <UiSelect v-if="kind === 'segment'" v-model="segment" class="mt-3" :label="t('campaigns.compose.segment')" :options="options" :placeholder="t('campaigns.compose.segmentPick')" :error="d.fieldError('segment')" />
        </template>
        <p v-else class="font-medium">{{ t(`campaigns.wizard.audience.who.${purpose}`) }}</p>
        <p class="mt-2 text-caption text-muted">{{ t('campaigns.wizard.audience.frozen') }}</p>
        <ul class="mt-2 flex list-disc flex-col gap-1 ps-5 text-caption text-muted">
          <li>{{ t(`campaigns.wizard.audience.rule.${purpose}`) }}</li>
          <li>{{ t('campaigns.wizard.audience.stop') }}</li>
        </ul>
        <NuxtLink v-if="can('contacts.consent.manage')" to="/campaigns/consent" class="mt-2 inline-block text-caption text-indigo hover:underline">{{ t('campaigns.wizard.audience.addConsent') }}</NuxtLink>
      </div>
      <div class="rounded-card border border-line bg-surface-page p-3.5" :aria-busy="busy">
        <p class="text-caption text-muted">{{ t('campaigns.wizard.audience.count') }}</p>
        <p v-if="!preview" class="mt-1 text-muted">{{ busy ? t('ui.loading') : t('campaigns.compose.afterMessage') }}</p>
        <div v-else class="flex items-baseline justify-between gap-3">
          <strong class="font-display text-kpi font-bold" :class="stale ? 'text-muted' : ''" data-audience-count>{{ num(preview.audience_count) }}</strong>
          <button type="button" class="relative text-caption text-indigo hit-44 hover:underline disabled:opacity-55" :disabled="busy" @click="d.save()">{{ t('campaigns.wizard.audience.recount') }}</button>
        </div>
        <dl v-if="chosen?.count != null && kind === 'segment'" class="mt-2 flex items-baseline justify-between border-t border-line pt-2 text-caption">
          <dt class="text-muted">{{ t('campaigns.compose.inSegment') }}</dt><dd>{{ num(chosen.count) }}</dd>
        </dl>
      </div>
    </div>
    <UiAlert v-if="preview && !stale && preview.audience_count === 0" tone="warning" class="mt-3" :title="t('campaigns.wizard.audience.emptyTitle')">
      {{ t(`campaigns.wizard.audience.empty.${preview.purpose}`) }}
      <template v-if="preview.purpose === 'marketing' && can('contacts.consent.manage')" #action>
        <UiButton to="/campaigns/consent" variant="secondary" size="sm"><UiIcon name="upload" :size="14" />{{ t('consent.import.cta') }}</UiButton>
      </template>
    </UiAlert>
  </CampaignSection>
</template>
