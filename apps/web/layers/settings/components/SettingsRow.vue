<script setup lang="ts">
/**
 * One row of a settings card: what it is and one line about it at the start, its control at the end. On a phone
 * the control goes below the text and fills the row (`inline` keeps a small control, a switch or a chip, beside it).
 *
 *   <SettingsRow :label="t('profile.name')" :hint="t('profile.nameHint')">
 *     <UiInput v-model="draft.name" :label="t('profile.name')" hide-label />
 *   </SettingsRow>
 *
 * The control keeps its own accessible name (`hide-label`): the row's text is not a `<label>`.
 * - `to`: the whole row is a link with a chevron (a phone row that opens a page; a section's sub-page).
 * - `auto`: the control is as wide as it needs from `md` (a theme picker, several buttons), not the usual 320 px.
 * - `stack`: the control always goes below the text (a wide editor, a list of choices).
 * - `#hint` for a hint with a link in it; `#label-end` for a chip after the label.
 */
const props = withDefaults(defineProps<{ label: string; hint?: string; inline?: boolean; auto?: boolean; stack?: boolean; to?: string; value?: string }>(), {
  hint: undefined, inline: false, auto: false, stack: false, to: undefined, value: undefined,
})
const NuxtLink = resolveComponent('NuxtLink')
const layout = computed(() => (props.stack ? 'flex-col' : props.inline || props.to ? 'items-center' : 'flex-col md:flex-row md:items-center'))
</script>

<template>
  <component :is="to ? NuxtLink : 'div'" :to="to" class="flex min-w-0 gap-x-6 gap-y-2.5 px-4 py-3" :class="[layout, to ? 'hover:bg-surface-hover' : '']">
    <div class="min-w-0 flex-1">
      <p class="flex flex-wrap items-center gap-x-2 font-medium">{{ label }}<slot name="label-end" /></p>
      <p v-if="hint || $slots.hint" class="mt-0.5 text-caption text-muted"><slot name="hint">{{ hint }}</slot></p>
    </div>
    <div v-if="$slots.default || value || to" class="flex min-w-0 items-center gap-2" :class="stack ? '' : inline || to ? 'shrink-0' : `${auto ? 'md:max-w-2/3' : 'md:w-80 md:max-w-1/2'} md:shrink-0 md:justify-end [&>*]:max-md:w-full`">
      <span v-if="value" class="truncate text-muted">{{ value }}</span>
      <slot />
      <UiIcon v-if="to" name="chevronRight" :size="16" class="shrink-0 text-muted" />
    </div>
  </component>
</template>
