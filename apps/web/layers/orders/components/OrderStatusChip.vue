<script setup lang="ts">
import { statusTone } from '../utils/orders'

/** An order's status as a chip. A confirmed order is the lime "Trik'd" chip with the mark. */
const props = defineProps<{ status?: string }>()
const { t } = useI18n()
const tone = computed(() => statusTone(props.status))
</script>

<template>
  <UiChip :tone="tone"><BrandMark v-if="tone === 'trik'" tone="current" :size="16" />{{ tone === 'trik' ? t('ui.trikd') : t(`order.status.${status ?? 'new'}`) }}</UiChip>
</template>
