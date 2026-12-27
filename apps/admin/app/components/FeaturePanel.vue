<script setup lang="ts">
import type { Feature } from '~/utils/features'

/** One feature beside the list (H21): who has it now and by which rule, what sellers without it see, its needs, its last changes, and the emergency off. */
const props = defineProps<{ feature: string; version: number }>()
const emit = defineEmits<{ close: []; emergency: [feature: Feature] }>()
const { t } = useI18n()
const session = useAdminSession()
const w = useFeatureWords()
const f = ref<Feature | null>(null)
const failed = ref(false)
async function load() {
  failed.value = false
  try {
    f.value = (await adminCall(() => useAdminApi().GET('/admin/features/{feature}', { params: { path: { feature: props.feature } } }))).data
  } catch {
    failed.value = !f.value
  }
}
useLive('features', load)
onMounted(load)
watch(() => props.version, load)
const list = (keys: string[]) => keys.map(w.name).join(' · ')
</script>

<template>
  <UiEndPanel :title="w.name(feature)" @close="emit('close')">
    <template #subtitle><span class="flex flex-wrap items-center gap-1.5 whitespace-normal"><HqCode :value="feature" /><template v-if="f"><UiChip v-if="f.stage" :tone="stageTone(f.stage)">{{ w.stage(f.stage) }}</UiChip><UiChip :tone="f.emergency_at ? 'bad' : 'mute'">{{ w.where(f) }}</UiChip></template></span></template>
    <UiErrorState v-if="failed" compact :message="t('ff.failed')" @retry="load" />
    <div v-else-if="!f" aria-busy="true"><span class="sr-only">{{ t('ui.loading') }}</span><UiSkeletonRows shape="lines" :rows="8" /></div>
    <template v-else>
      <UiEndPanelSection :title="t('ff.who')">
        <p class="mb-1 text-caption text-muted">{{ t('ff.onOf', { n: w.num(f.on), w: w.num(f.workspaces) }, f.workspaces ?? 0) }}</p>
        <HqFacts><HqFact v-for="r in ruleRows(f.by_rule)" :key="r.rule" :label="w.rule(r.rule)" :value="w.num(r.n)" /></HqFacts>
        <p v-if="picksIgnored(f) && f.picks?.length" class="mt-2 text-caption text-warning">{{ t(`ff.picks.no.${picksIgnored(f)}`) }}</p>
      </UiEndPanelSection>
      <UiEndPanelSection :title="t('ff.without')">
        <p class="font-medium">{{ t(`ff.viewLong.${f.seller_view}`) }}</p>
        <p class="mt-0.5 text-caption text-muted">{{ t(`ff.viewHint.${f.seller_view}`) }}</p>
      </UiEndPanelSection>
      <UiEndPanelSection v-if="f.needs.length || f.needed_by.length" :title="t('ff.needs.title')">
        <HqFacts>
          <HqFact v-if="f.needs.length" :label="t('ff.needs.needs')" :value="list(f.needs)" />
          <HqFact v-if="f.needed_by.length" :label="t('ff.needs.neededBy')" :value="list(f.needed_by)" />
        </HqFacts>
      </UiEndPanelSection>
      <UiEndPanelSection :title="t('ff.last')">
        <p v-if="!f.history?.length" class="text-caption text-muted">{{ t('ff.noHistory') }}</p>
        <ul v-else class="flex flex-col gap-2.5">
          <li v-for="(h, i) in f.history.slice(0, 3)" :key="i">{{ w.action(h.action ?? '') }}<span class="block text-caption text-muted"><HqPerson :name="h.actor" plain /> · {{ w.when(h.at) }}<template v-if="h.reason"> · <span dir="auto">“{{ h.reason }}”</span></template></span></li>
        </ul>
      </UiEndPanelSection>
      <div class="flex flex-wrap gap-2">
        <UiButton size="sm" class="flex-1" :to="`/features/${feature}`">{{ t('ff.open') }}</UiButton>
        <UiButton v-if="session.can('platform.flags.manage')" size="sm" class="flex-1" :variant="f.emergency_at ? 'secondary' : 'danger-quiet'" @click="emit('emergency', f)"><UiIcon :name="f.emergency_at ? 'undo' : 'ban'" :size="14" />{{ t(f.emergency_at ? 'ff.emergency.lift' : 'ff.emergency.off') }}</UiButton>
      </div>
      <p class="text-caption text-muted">{{ t('ff.emergency.note') }}</p>
    </template>
  </UiEndPanel>
</template>
