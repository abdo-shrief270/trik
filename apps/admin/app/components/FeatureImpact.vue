<script setup lang="ts">
import type { FeatureEffect } from '~/utils/features'

/** What a change would do, as the API worked it out: how many workspaces gain and lose what, and what a need would keep off. */
defineProps<{ effect: FeatureEffect | null; busy: boolean; failed: boolean; reason?: string | null }>()
const { t } = useI18n()
const w = useFeatureWords()
</script>

<template>
  <div class="rounded-control bg-surface-page px-3 py-2.5" :aria-busy="busy || undefined" data-test="feature-effect">
    <p class="text-caption font-semibold text-muted">{{ t('ff.effect.title') }}</p>
    <UiSkeleton v-if="busy && !effect" class="mt-2 h-4 w-40" />
    <p v-else-if="failed" class="mt-1 text-caption text-danger">{{ reason ?? t('ff.effect.failed') }}</p>
    <template v-else-if="effect">
      <p v-if="!effectLines(effect).length" class="mt-1">{{ t('ff.effect.none') }}</p>
      <ul v-else class="mt-1 flex flex-col gap-1" :class="busy ? 'opacity-55' : ''">
        <li v-for="l in effectLines(effect)" :key="l.feature">
          <span class="font-medium">{{ w.name(l.feature) }}</span>
          <span v-if="l.on" class="block text-success">{{ t('ff.effect.on', { n: w.num(l.on) }) }}</span>
          <span v-if="l.off" class="block text-danger">{{ t('ff.effect.off', { n: w.num(l.off) }) }}</span>
        </li>
      </ul>
      <p v-if="effect.kept" class="mt-1">{{ t('ff.effect.kept', { n: w.num(effect.kept) }) }}</p>
      <p v-if="effect.at && Date.parse(effect.at) > Date.now() + 60_000" class="mt-1 text-caption text-muted">{{ t('ff.effect.at', { when: w.when(effect.at) }) }}</p>
    </template>
  </div>
</template>
