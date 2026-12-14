<script setup lang="ts">
import { deliveryTone, isDeliveryStatus } from '../utils/ops'

/**
 * Where the parcel is (`order.delivery.status`), as a chip for lists and cards. Renders nothing before the courier's
 * first update, or for a status this build has no words for.
 *
 *   <DeliveryChip :status="order.delivery?.status" />
 */
const props = defineProps<{ status?: string | null }>()
const { t } = useI18n()
const known = computed(() => (isDeliveryStatus(props.status) ? props.status : null))
</script>

<template>
  <UiBadge v-if="known" :tone="deliveryTone(known)"><UiIcon name="truck" :size="13" />{{ t(`ops.delivery.${known}`) }}</UiBadge>
</template>
