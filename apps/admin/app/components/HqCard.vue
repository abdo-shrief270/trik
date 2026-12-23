<script setup lang="ts">
/**
 * HQ's section card: the title with its muted line beside it, something at the end (a chip, a link, a button), then the
 * body. `flush` for a table or list that runs edge to edge. `tone="danger"` is the red outline of what stops things.
 */
withDefaults(defineProps<{ title: string; sub?: string; flush?: boolean; level?: 2 | 3; tone?: 'default' | 'danger' | 'current' }>(), { sub: undefined, flush: false, level: 2, tone: 'default' })
const id = useId()
</script>

<template>
  <section class="min-w-0 rounded-card border bg-surface" :class="{ default: 'border-line', danger: 'border-danger/40', current: 'border-indigo' }[tone]" :aria-labelledby="id">
    <header class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5 px-4 pt-3" :class="flush ? 'border-b border-line pb-3' : ''">
      <component :is="`h${level}`" :id="id" class="text-title font-semibold"><bdi>{{ title }}</bdi></component>
      <slot name="chips" />
      <p v-if="sub || $slots.sub" class="min-w-0 text-caption text-muted"><slot name="sub">{{ sub }}</slot></p>
      <div v-if="$slots.end" class="ms-auto flex flex-wrap items-center gap-2"><slot name="end" /></div>
    </header>
    <div :class="flush ? '' : 'px-4 pt-2 pb-4'"><slot /></div>
    <footer v-if="$slots.footer" class="border-t border-line px-4 py-2.5 text-caption text-muted"><slot name="footer" /></footer>
  </section>
</template>
