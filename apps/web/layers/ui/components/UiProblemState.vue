<script setup lang="ts">
import type { PropType } from 'vue'

/**
 * A page or a panel that cannot be used, and who can change that (M3, M9). Not an error: nothing failed, so
 * nothing is red. For a failed load use UiErrorState.
 *
 *   <UiProblemState kind="permission" :title="t('campaigns.ownersOnly')" :body="t('campaigns.askOwner', { name })">
 *     <UiButton to="/" variant="secondary">{{ t('shell.backHome') }}</UiButton>
 *   </UiProblemState>
 *
 * `kind` picks the glyph and the default title: `permission` (your role cannot), `feature-off` (not turned on for
 * this workspace), `hidden` (the page is not part of your workspace), `locked` (in a bigger plan), `soon`
 * (announced, not on yet), `offline`, `suspended`, `unavailable` (the account will not load) and `not-found`.
 * Give the body and one or two buttons in the slot. `centered` for a whole page before the shell can draw.
 * The title is announced once when the state appears (role="status").
 */
const props = defineProps({
  kind: { type: String as PropType<'permission' | 'feature-off' | 'hidden' | 'locked' | 'soon' | 'offline' | 'suspended' | 'unavailable' | 'not-found'>, default: 'permission' },
  title: { type: String, default: undefined },
  body: { type: String, default: undefined },
  compact: { type: Boolean, default: false },
  centered: { type: Boolean, default: false },
})
const { t } = useI18n()
const icons = { permission: 'lock', 'feature-off': 'info', hidden: 'info', locked: 'lock', soon: 'clock', offline: 'offline', suspended: 'ban', unavailable: 'alert', 'not-found': 'search' } as const
const key = computed(() => ({ permission: 'permission', 'feature-off': 'featureOff', hidden: 'hidden', locked: 'locked', soon: 'soon', offline: 'offline', suspended: 'suspended', unavailable: 'unavailable', 'not-found': 'notFound' })[props.kind])
</script>

<template>
  <div class="flex flex-col px-4" :class="[compact ? 'py-5' : 'py-8', centered ? 'items-center justify-center text-center' : 'items-start text-start']">
    <!-- the live region is around the heading, not on it: a role there would take the heading away from screen readers -->
    <div role="status">
      <h2 class="flex items-center gap-2 font-semibold" :class="compact ? 'text-body' : 'text-title'">
        <UiIcon :name="icons[kind]" :size="16" class="text-muted" />{{ title ?? t(`ui.problem.${key}.title`) }}
      </h2>
    </div>
    <p class="mt-1 max-w-md text-muted"><slot name="body">{{ body ?? t(`ui.problem.${key}.body`) }}</slot></p>
    <div v-if="$slots.default" class="mt-3 flex flex-wrap gap-2" :class="centered ? 'justify-center' : ''"><slot /></div>
  </div>
</template>
