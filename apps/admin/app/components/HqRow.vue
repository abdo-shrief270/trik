<script setup lang="ts">
/**
 * A table row on a phone (HqTable's `#phone` slot): the title with a time or a chip at the end, muted lines under it,
 * then chips or buttons. With `to` or `press` the whole row opens it; what is in the default slot stays clickable.
 */
type Part = string | number | false | null | undefined
defineProps<{ title?: string | null; code?: boolean; end?: string | null; lines?: (Part | Part[])[]; to?: string; press?: boolean }>()
const emit = defineEmits<{ press: [] }>()
/** each part keeps its own direction (U+2068 … U+2069): a network or a cron line reads the same inside Arabic */
const text = (line: Part | Part[]) => (Array.isArray(line) ? line : [line]).filter((p) => p || p === 0).map((p) => `\u2068${p}\u2069`).join(' · ')
const STRETCH = 'text-start after:absolute after:inset-0 focus-visible:!outline-none focus-visible:after:shadow-focus'
</script>

<template>
  <div class="relative flex items-start gap-2.5 px-4 py-3 font-normal">
    <slot name="lead" />
    <div class="min-w-0 flex-1">
      <div class="flex items-start justify-between gap-3">
        <p class="min-w-0 font-semibold break-words">
          <NuxtLink v-if="to" :to="to" :class="STRETCH"><slot name="title"><HqCode v-if="code" :value="title ?? '–'" /><bdi v-else>{{ title ?? '–' }}</bdi></slot></NuxtLink>
          <button v-else-if="press" type="button" :class="STRETCH" @click="emit('press')"><slot name="title"><HqCode v-if="code" :value="title ?? '–'" /><bdi v-else>{{ title ?? '–' }}</bdi></slot></button>
          <slot v-else name="title"><HqCode v-if="code" :value="title ?? '–'" /><bdi v-else>{{ title ?? '–' }}</bdi></slot>
        </p>
        <div v-if="end || $slots.end" class="shrink-0 text-end text-caption text-muted"><slot name="end">{{ end }}</slot></div>
      </div>
      <template v-for="(line, i) in lines" :key="i"><p v-if="text(line)" class="text-caption break-words text-muted"><bdi>{{ text(line) }}</bdi></p></template>
      <div v-if="$slots.default" class="relative mt-1.5 flex flex-wrap items-center gap-1.5"><slot /></div>
    </div>
  </div>
</template>
