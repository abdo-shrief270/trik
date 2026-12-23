<script setup lang="ts">
/**
 * Initials on a stable tint (the same person or workspace always gets the same colour). Decorative: put the name next to it.
 *
 *   <UiAvatar :id="member.id" :name="member.name" size="sm" />
 *
 * A person is one letter ("M"); a workspace or a store (`square`) is two ("LF").
 * Sizes: `xs` 26, `sm` 32, `md` 34 (a list row), `lg` 44. `square` for a workspace or a store.
 */
const props = withDefaults(defineProps<{ name: string; id?: string; size?: 'xs' | 'sm' | 'md' | 'lg'; square?: boolean }>(), { id: undefined, size: 'md', square: false })
const letters = computed(() => initials(props.name, props.square ? 2 : 1))
const color = computed(() => tint(props.id ?? props.name))
</script>

<template>
  <span
    class="inline-grid shrink-0 place-items-center font-semibold select-none"
    :class="[color, square ? 'rounded-control' : 'rounded-pill', { xs: 'size-[26px] text-micro', sm: 'size-8 text-xs', md: 'size-[34px] text-sm', lg: 'size-11 text-base' }[size]]"
    aria-hidden="true"
  >{{ letters }}</span>
</template>
