<script setup lang="ts">
import type { FeatureEffect } from '~/utils/features'

/**
 * What a change would do, as the API worked it out: how many workspaces gain and lose what, and what a need would keep
 * off. `keep` (the plan matrix) says what happens to those whose plan loses a feature: they are not cut off now.
 */
const props = withDefaults(defineProps<{ effect: FeatureEffect | null; busy: boolean; failed: boolean; reason?: string | null; keep?: string }>(), { reason: null, keep: 'lock' })
const emit = defineEmits<{ again: [] }>()
const { t } = useI18n()
const w = useFeatureWords()
const off = computed(() => (props.keep === 'renewal' ? 'ff.effect.offRenewal' : props.keep === 'forever' ? 'ff.effect.offForever' : 'ff.effect.off'))
</script>

<template>
  <div class="rounded-control bg-surface-page px-3 py-2.5" :aria-busy="busy || undefined" data-test="feature-effect">
    <p class="text-caption font-semibold text-muted">{{ t('ff.effect.title') }}</p>
    <UiSkeleton v-if="busy && !effect" class="mt-2 h-4 w-40" />
    <template v-else-if="failed">
      <p class="mt-1 text-caption text-danger">{{ reason ?? t('ff.effect.failed') }}</p>
      <button type="button" class="relative mt-1 text-caption font-medium text-indigo hit-44 hover:underline" @click="emit('again')">{{ t('ui.error.retry') }}</button>
    </template>
    <template v-else-if="effect">
      <p v-if="!effectLines(effect).length" class="mt-1">{{ t('ff.effect.none') }}</p>
      <ul v-else class="mt-1 flex flex-col gap-1" :class="busy ? 'opacity-55' : ''">
        <li v-for="l in effectLines(effect)" :key="l.feature">
          <span class="font-medium">{{ w.name(l.feature) }}</span>
          <span v-if="l.on" class="block text-success">{{ t('ff.effect.on', { n: w.workspaces(l.on) }) }}</span>
          <span v-if="l.off" class="block" :class="keep === 'lock' ? 'text-danger' : 'text-warning'">{{ t(off, { n: w.workspaces(l.off) }) }}</span>
        </li>
      </ul>
      <p v-if="effect.at && Date.parse(effect.at) > Date.now() + 60_000" class="mt-1 text-caption text-muted">{{ t('ff.effect.at', { when: w.when(effect.at) }) }}</p>
    </template>
  </div>
</template>
