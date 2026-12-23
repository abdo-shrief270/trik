<script setup lang="ts">
import { ASSIST_TONES, type useReplyAssist } from '../composables/useReplyAssist'

/**
 * The suggested reply above the box (W19): a draft from the chat and the approved knowledge, never sent by itself.
 * "Use this reply" puts it in the box to be read and changed. A fact the assistant did not have shows as a marked [?].
 */
const props = defineProps<{ assist: ReturnType<typeof useReplyAssist> }>()
const emit = defineEmits<{ use: [string] }>()
const { t } = useI18n()
const { suggestion, summary, busy, problem } = props.assist

const parts = computed(() => (suggestion.value?.text ?? '').split(/(\[[?؟]\])/).filter(Boolean).map((text) => ({ text, gap: /^\[[?؟]\]$/.test(text) })))
const gaps = computed(() => parts.value.some((p) => p.gap))
/** Translate offers the other language of the draft. */
const target = computed(() => (/[؀-ۿ]/.test(suggestion.value?.text ?? '') ? 'en' as const : 'ar' as const))
</script>

<template>
  <section class="mb-2.5 max-h-[45dvh] overflow-y-auto rounded-card border border-indigo/20 bg-surface-selected px-3 py-2.5" :aria-label="t('inbox.assist.title')" :aria-busy="!!busy" data-assist>
    <header class="flex items-start gap-2">
      <UiIcon name="sparkle" :size="15" class="mt-0.5 shrink-0 text-indigo" />
      <p class="min-w-0 flex-1 text-caption text-muted"><span class="font-semibold text-indigo">{{ t('inbox.assist.title') }}</span> · {{ t('inbox.assist.draft') }}</p>
      <UiButton icon="refresh" variant="ghost" size="sm" :label="t('inbox.assist.again')" :disabled="!!busy" @click="assist.suggest()" />
      <UiButton icon="x" variant="ghost" size="sm" :label="t('inbox.assist.close')" @click="assist.close()" />
    </header>
    <p v-if="problem" role="alert" class="mt-1 text-caption text-warning">{{ t(`inbox.assist.errors.${problem}`) }}</p>
    <p v-if="busy === 'suggest' && !suggestion" class="mt-1 flex items-center gap-2 text-muted"><UiSpinner :size="14" />{{ t('inbox.assist.working') }}</p>
    <div v-if="summary" class="mt-1.5 rounded-control border border-line bg-surface px-2.5 py-2">
      <p class="text-caption font-semibold">{{ t('inbox.assist.summary') }}</p>
      <p class="break-words whitespace-pre-wrap" dir="auto">{{ summary }}</p>
    </div>
    <template v-if="suggestion">
      <p class="mt-1 leading-relaxed break-words whitespace-pre-wrap" :class="busy && busy !== 'summary' ? 'opacity-60' : ''" dir="auto" data-assist-text><template v-for="(p, i) in parts" :key="i"><mark v-if="p.gap" class="rounded-chip bg-warning-bg px-0.5 font-semibold text-warning">{{ p.text }}</mark><template v-else>{{ p.text }}</template></template></p>
      <p v-if="suggestion.sources.length" class="mt-1 text-caption text-muted">{{ t('inbox.assist.from') }} <bdi>{{ suggestion.sources.join(' · ') }}</bdi></p>
      <p v-if="gaps" class="mt-0.5 text-caption text-warning">{{ t('inbox.assist.missing') }}</p>
    </template>
    <div v-if="suggestion || !busy" class="mt-2 flex flex-wrap items-center gap-1.5">
      <template v-if="suggestion">
        <UiButton size="sm" variant="secondary" data-assist-use :disabled="!!busy && busy !== 'summary'" @click="emit('use', suggestion.text)"><UiIcon name="check" :size="14" />{{ t('inbox.assist.use') }}</UiButton>
        <UiMenu :label="t('inbox.assist.tone')" placement="up-start" width="w-44">
          <template #trigger="{ toggle, attrs }"><UiButton size="sm" variant="secondary" :loading="busy === 'rewrite'" :disabled="!!busy" v-bind="attrs" @click="toggle"><UiIcon name="edit" :size="14" />{{ t('inbox.assist.tone') }}<UiIcon name="chevronDown" :size="14" /></UiButton></template>
          <template #default="{ close }"><UiMenuItem v-for="tone in ASSIST_TONES" :key="tone" @click="close(); assist.compose('rewrite', { tone })">{{ t(`inbox.assist.tones.${tone}`) }}</UiMenuItem></template>
        </UiMenu>
        <UiButton size="sm" variant="secondary" :loading="busy === 'translate'" :disabled="!!busy" @click="assist.compose('translate', { target_language: target })"><UiIcon name="globe" :size="14" />{{ t(target === 'ar' ? 'inbox.assist.toArabic' : 'inbox.assist.toEnglish') }}</UiButton>
        <UiButton size="sm" variant="secondary" :loading="busy === 'spelling'" :disabled="!!busy" @click="assist.compose('spelling')">{{ t('inbox.assist.spelling') }}</UiButton>
      </template>
      <UiButton v-if="!summary" size="sm" variant="ghost" :loading="busy === 'summary'" :disabled="!!busy" @click="assist.summarise()"><UiIcon name="menu" :size="14" />{{ t('inbox.assist.summarise') }}</UiButton>
    </div>
  </section>
</template>
