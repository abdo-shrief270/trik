<script setup lang="ts">
/**
 * A white card, and with a `title` a page section (heading, description, actions, body, footer).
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
    <header v-if="title || $slots.actions" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3 px-5 pt-5 sm:px-6" :class="flush ? 'border-b border-line pb-4' : 'pb-1'">
      <div class="min-w-0">
        <div class="flex items-center gap-1.5">
          <component :is="`h${level}`" v-if="title" :id="id" class="font-bold" :class="level === 2 ? 'text-title' : 'text-body'">{{ title }}</component>
          <slot name="help" />
        </div>
        <p v-if="description" class="mt-1 text-sm leading-relaxed text-muted">{{ description }}</p>
      </div>
      <div v-if="$slots.actions" class="flex flex-wrap items-center gap-2"><slot name="actions" /></div>
    </header>
    <div :class="flush ? '' : 'p-5 sm:p-6'"><slot /></div>
    <footer v-if="$slots.footer" class="border-t border-line px-5 py-3 sm:px-6"><slot name="footer" /></footer>
  </component>
</template>
