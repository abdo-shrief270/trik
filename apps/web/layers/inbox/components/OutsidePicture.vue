<script setup lang="ts">
import { pictureUrl } from '../utils/attachments'

/**
 * A picture kept on somebody else's site (Meta's, or the shop's own logo): asked for without telling that site which page
 * asked. When it is not https, has expired, or the page's security policy does not allow it, the slot stands in its
 * place at the same size.
 */
const props = defineProps<{ src: string | null | undefined; alt?: string }>()
const url = computed(() => pictureUrl(props.src))
const failed = ref(false)
watch(url, () => (failed.value = false))
</script>

<template>
  <img v-if="url && !failed" :src="url" :alt="alt ?? ''" referrerpolicy="no-referrer" loading="lazy" decoding="async" class="object-cover" @error="failed = true">
  <slot v-else />
</template>
