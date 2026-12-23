<script setup lang="ts">
import type { UpdateView } from '../../shared/view'

/** An incident's updates, newest first: the status chip, then the words and the time. Plain text: never HTML. */
defineProps<{ updates: UpdateView[] }>()
</script>

<template>
  <ol v-if="updates.length" class="tl">
    <li v-for="(u, n) in updates" :key="n">
      <span class="tl-s"><span v-if="u.label" :class="`chip ${u.tone}`">{{ u.label }}</span></span>
      <span class="tl-b"><span class="pre">{{ u.body }}</span><time v-if="u.time" class="small muted" :datetime="u.at">{{ u.time }}</time></span>
    </li>
  </ol>
</template>
