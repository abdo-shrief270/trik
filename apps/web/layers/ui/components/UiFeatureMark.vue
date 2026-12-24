<script setup lang="ts">
/**
 * The one mark a feature's state puts on a menu item, a page title or a button (M9): a dot for New, a lock for
 * Locked, the word Soon, the chips Beta and Pilot, the word Off (turned off while in use). Never two marks on one
 * item; `on` and `hidden` draw nothing.
 *
 *   <UiFeatureMark :state="features.view('automations')" />
 *
 * `long` writes the words out beside a page title ("Coming soon", "In the Growth plan" with `plan`).
 */
const props = withDefaults(defineProps<{ state: 'on' | 'new' | 'locked' | 'soon' | 'coming_soon' | 'beta' | 'pilot' | 'off' | 'hidden'; long?: boolean; plan?: string }>(), { long: false, plan: undefined })
const { t } = useI18n()
const state = computed(() => (props.state === 'coming_soon' ? 'soon' : props.state))
</script>

<template>
  <span v-if="state === 'new' && !long" class="size-2 shrink-0 rounded-pill bg-indigo" role="img" :aria-label="t('ui.feature.new')" />
  <UiChip v-else-if="state === 'new'" tone="info">{{ t('ui.feature.new') }}</UiChip>
  <UiChip v-else-if="state === 'locked' && long" tone="mute" icon="lock">{{ plan ? t('ui.feature.inPlan', { plan }) : t('ui.feature.locked') }}</UiChip>
  <UiIcon v-else-if="state === 'locked'" name="lock" :size="13" class="shrink-0 text-muted" :label="t('ui.feature.locked')" />
  <UiChip v-else-if="state === 'soon'" tone="mute">{{ long ? t('ui.feature.comingSoon') : t('ui.feature.soon') }}</UiChip>
  <UiChip v-else-if="state === 'beta'" tone="info">{{ t('ui.feature.beta') }}</UiChip>
  <UiChip v-else-if="state === 'pilot'" tone="info">{{ t('ui.feature.pilot') }}</UiChip>
  <UiChip v-else-if="state === 'off'" tone="mute">{{ t('ui.feature.off') }}</UiChip>
</template>
