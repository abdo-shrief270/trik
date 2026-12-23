<script setup lang="ts">
/**
 * A list whose rows move with meaning (M7): a new row slides in, a moved row glides to its place (FLIP), a done
 * row collapses. Wrap the rows of a conversation list, an order list or "Do next"; every row needs a stable `:key`.
 *
 *   <UiListMotion tag="ul" :keys="orders.map((o) => o.id)">
 *     <li v-for="o in orders" :key="o.id">…</li>
 *   </UiListMotion>
 *
 * `keys` (the rows' keys, in order) lets it stay still when it should: more than 12 rows changed at once (a new
 * page, a filter), the pointer is over the list (a row never jumps under the pointer), or reduced motion. In a list
 * longer than 12 rows a new row slides in, but the others take their places at once: gliding a long list on every
 * message is work the browser does while someone types. Without `keys` nothing moves (development warns).
 * Only transform and opacity move, and there are no loops.
 */
const props = withDefaults(defineProps<{ tag?: string; keys?: string[] }>(), { tag: 'div', keys: undefined })
const reduced = useReducedMotion()
const hovering = ref(false)
const still = ref(false)
const long = computed(() => !props.keys || props.keys.length > MAX_MOVING_ROWS)
if (import.meta.dev && !props.keys) console.warn('[UiListMotion] pass `keys` (the rows\' keys, in order): without it no row moves')
// decided before the DOM changes, so the classes are there when the rows move
watch(() => props.keys, (now, before) => {
  if (!now || !before) return
  still.value = !listShouldAnimate(changedRows(before, now), { reduced: reduced.value, hovering: hovering.value })
}, { flush: 'pre' })
</script>

<template>
  <TransitionGroup
    name="ui-list"
    :tag="tag"
    class="relative"
    :class="{ 'ui-list-still': still || reduced || !keys, 'ui-list-long': long }"
    @pointerenter="hovering = true"
    @pointerleave="hovering = false"
  >
    <slot />
  </TransitionGroup>
</template>
