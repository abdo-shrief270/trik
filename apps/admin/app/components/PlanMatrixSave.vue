<script setup lang="ts">
import type { FeatureEffect, MatrixTick } from '~/utils/features'

/** "Before you save" for the plan matrix (H23): each change, what it does to today's customers, what they keep, and the reason. */
defineProps<{
  changes: MatrixTick[]; limitChanges: { plan: string; name: string; from: number; to: number | null; workspaces: number }[]; losing: boolean; keeps: { value: string; label: string }[]
  effect: FeatureEffect | null; previewing: boolean; previewFailed: boolean; previewWhy: string | null; keepAs: string; saving: boolean; canSave: boolean; error: string | null; total: number
}>()
const emit = defineEmits<{ save: []; discard: []; again: [] }>()
const reason = defineModel<string>('reason', { required: true })
const keep = defineModel<string>('keep', { required: true })
const { t } = useI18n()
const w = useFeatureWords()
</script>

<template>
  <HqCard :title="t('pf.before')">
    <p v-if="!total" class="text-muted">{{ t('ff.save.none') }}</p>
    <template v-else>
      <ul class="flex flex-col gap-2">
        <li v-for="c in changes" :key="`${c.feature}.${c.plan}`">{{ t(c.included ? 'pf.addedTo' : 'pf.removedFrom', { feature: w.name(c.feature), plan: w.plan(c.plan) }) }}</li>
        <li v-for="c in limitChanges" :key="`${c.plan}.${c.name}`">{{ t('pf.limitChange', { limit: t(`pf.limit.${c.name}`), plan: w.plan(c.plan), from: w.num(c.from), to: c.to === null ? '–' : w.num(c.to) }) }}</li>
      </ul>
      <FeatureImpact v-if="changes.length" class="mt-3" :effect="effect" :busy="previewing" :failed="previewFailed" :reason="previewWhy" :keep="keepAs" @again="emit('again')" />
      <p v-if="limitChanges.length" class="mt-2 text-caption text-muted">{{ t('pf.limitRule') }}</p>
      <div v-if="losing" class="mt-3"><p class="mb-2 font-medium">{{ t('pf.keepTitle') }}</p><HqChoices v-model="keep" :label="t('pf.keepTitle')" :options="keeps" /><p class="mt-2 text-caption text-muted">{{ t('pf.keepHint') }}</p></div>
    </template>
  </HqCard>
  <HqCard v-if="total" :title="t('ui.save')">
    <form class="flex flex-col gap-3" @submit.prevent="emit('save')">
      <UiTextarea v-model="reason" :label="t('actions.reason')" :hint="t('ff.save.reasonHint')" :placeholder="t('pf.why')" :rows="2" :maxlength="500" dir="auto" />
      <UiAlert v-if="error" tone="danger" live="assertive">{{ error }}</UiAlert>
      <UiButton type="submit" block :loading="saving" :disabled="!canSave">{{ t(total === 1 ? 'pf.saveOne' : 'pf.saveN', { n: w.num(total) }) }}</UiButton>
      <UiButton variant="secondary" block :disabled="saving" @click="emit('discard')">{{ t('ui.discard') }}</UiButton>
      <p class="flex items-start gap-1.5 text-caption text-muted"><UiIcon name="lock" :size="12" class="mt-[3px] shrink-0" />{{ t('ff.save.wide') }}</p>
    </form>
  </HqCard>
</template>
