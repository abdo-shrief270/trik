<script setup lang="ts">
import { eventLine, type OrderEvent } from '../utils/orders'

/**
 * Something that happened to one of the customer's orders, as one small centred line between the messages (W1): what,
 * on which order (a link), and the teammate who did it. Nothing for a kind this build has no words for.
 */
const props = defineProps<{ event: OrderEvent; currency: string; actorName?: string | null }>()
const { t, locale } = useI18n()
const line = computed(() => eventLine(props.event, (amount) => formatMoney({ amount, currency: props.currency }, locale.value)))
const params = computed(() => Object.fromEntries(Object.entries(line.value?.params ?? {}).map(([k, v]) => [k, isolate(v)])))
const TONE = { muted: 'text-muted', danger: 'text-danger', success: 'text-success' } as const
</script>

<template>
  <p v-if="line" class="text-center text-caption text-balance text-muted" :data-order-event="event.type">
    <UiIcon v-if="line.icon" :name="line.icon" :size="12" class="me-1 inline-block align-[-1px]" :class="TONE[line.tone]" />{{ t(line.key, params) }}
    · <NuxtLink :to="`/orders/${event.order_id}`" class="relative font-medium text-indigo hit-44 hover:underline" dir="ltr">#{{ orderNo(event.order_number) }}</NuxtLink>
    <template v-if="actorName"> · <bdi>{{ actorName }}</bdi></template>
    · <time :datetime="event.at">{{ clockTime(event.at, locale) }}</time>
  </p>
</template>
