<script setup lang="ts">
import type { FeatureEffect } from '~/utils/features'

/** The features that keep a change from reaching some workspaces, and turning them on in the same change (`tell`: only said, where the API can't). */
withDefaults(defineProps<{ effect: FeatureEffect | null; tell?: boolean }>(), { tell: false })
const model = defineModel<boolean>({ required: true })
const { t } = useI18n()
const w = useFeatureWords()
</script>

<template>
  <div v-if="effect?.needs?.length || model" class="rounded-control border border-warning/40 bg-warning-bg p-3 text-warning" data-test="feature-needs">
    <p v-if="effect?.needs?.length">{{ t('ff.needsOff', { list: effect.needs.map((n) => t('ff.needsOffOne', { feature: w.name(n.feature ?? ''), n: w.workspaces(n.workspaces) })).join(t('states.listSep')) }) }}</p>
    <UiCheckbox v-if="!tell" v-model="model" class="mt-2" :label="t('ff.withNeeds')" />
  </div>
</template>
