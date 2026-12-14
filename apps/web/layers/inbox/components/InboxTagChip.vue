<script setup lang="ts">
import { tagDot } from '../utils/tools'

/** A conversation tag: a dot in the tag's colour and its name (never colour alone). */
defineProps<{ tag: { name: string; color?: string | null } }>()
</script>

<template>
  <span class="inline-flex max-w-40 items-center gap-1.5 rounded-md border border-line bg-surface px-1.5 py-0.5 text-xs font-medium text-ink">
    <span class="size-2 shrink-0 rounded-chip" :class="tagDot(tag.color)" aria-hidden="true" />
    <span class="truncate" dir="auto">{{ tag.name }}</span>
  </span>
</template>
