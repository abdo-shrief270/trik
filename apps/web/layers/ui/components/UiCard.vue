<script setup lang="ts">
/**
 * A card, and with a `title` a page section (heading, description, actions, body, footer).
 *
 *   <UiCard :title="t('team.members')" :description="t('team.membersSub')">
 *     <template #actions><UiButton size="sm" @click="invite">{{ t('team.invite') }}</UiButton></template>
 *     …
 *   </UiCard>
 *
 * `flush` removes the body padding (a table or list that runs edge to edge; the header then gets a divider).
 * Slots: default, `actions`, `help` (a UiHelp after the title), `footer`. `level` sets the heading level (2 or 3).
 */
withDefaults(defineProps<{ title?: string; description?: string; flush?: boolean; level?: 2 | 3; as?: string }>(), {
  title: undefined,
  description: undefined,
  flush: false,
  level: 2,
  as: 'section',
})
const id = useId()
</script>

<template>
  <component :is="as" class="rounded-card border border-line bg-surface" :aria-labelledby="title ? id : undefined">
    <header v-if="title || $slots.actions" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 pt-3" :class="flush ? 'border-b border-line pb-3' : 'pb-0'">
      <div class="min-w-0">
        <div class="flex items-center gap-1.5">
          <component :is="`h${level}`" v-if="title" :id="id" class="font-semibold" :class="level === 2 ? 'text-title' : 'text-body'">{{ title }}</component>
          <slot name="help" />
        </div>
        <p v-if="description" class="mt-0.5 text-caption text-muted">{{ description }}</p>
      </div>
      <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2"><slot name="actions" /></div>
    </header>
    <div :class="flush ? '' : title || $slots.actions ? 'px-4 pt-2.5 pb-4' : 'p-4'"><slot /></div>
    <footer v-if="$slots.footer" class="border-t border-line px-4 py-2.5"><slot name="footer" /></footer>
  </component>
</template>
