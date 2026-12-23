<script setup lang="ts">
/**
 * A card of a settings page: a heading, one line about it, and rows (SettingsRow) divided by hairlines.
 *
 *   <SettingsCard :title="t('profile.you')" :description="…">
 *     <template #actions><UiButton size="sm" variant="secondary">…</UiButton></template>
 *     <SettingsRow :label="…" :hint="…"> <UiInput … hide-label /> </SettingsRow>
 *   </SettingsCard>
 *
 * - `tone="danger"`: the danger zone (a red edge; its buttons are `variant="danger-quiet"` or `danger`).
 * - `padded`: the body is not rows (a note, a chart): it gets the card's padding and no dividers.
 * - `flush`: the body is one thing that brings its own lines (a UiTable with `class="border-0"`).
 * - `#actions` sits at the end of the heading (a button, a chip, "Saved at once"); `#footer` below a hairline.
 */
withDefaults(defineProps<{ title?: string; description?: string; tone?: 'default' | 'danger'; padded?: boolean; level?: 2 | 3 }>(), {
  title: undefined, description: undefined, tone: 'default', padded: false, level: 2,
})
const id = useId()
</script>

<template>
  <section class="min-w-0 scroll-mt-14 rounded-card border bg-surface" :class="tone === 'danger' ? 'border-danger/40' : 'border-line'" :aria-labelledby="title ? id : undefined">
    <header v-if="title || $slots.actions" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-line px-4 py-3">
      <div class="min-w-0 flex-1 basis-32">
        <component :is="`h${level}`" v-if="title" :id="id" class="text-title font-semibold">{{ title }}</component>
        <p v-if="description || $slots.description" class="mt-0.5 text-caption text-muted"><slot name="description">{{ description }}</slot></p>
      </div>
      <div v-if="$slots.actions" class="flex shrink-0 flex-wrap items-center gap-2 text-caption text-muted"><slot name="actions" /></div>
    </header>
    <div class="[&_[data-stacked]]:p-3" :class="padded ? 'p-4' : 'divide-y divide-line-soft'"><slot /></div>
    <footer v-if="$slots.footer" class="border-t border-line px-4 py-2.5 text-caption text-muted"><slot name="footer" /></footer>
  </section>
</template>
