<script setup lang="ts">
import { returnTone } from '../utils/returns'

/** An order's returns and exchanges (#197), each a link to its place in the returns list. Nothing where couriers are off, or there are none. */
const props = defineProps<{ orderId: string; refreshKey: number }>()
const { t } = useI18n()
const when = useWhen()
const session = useSessionStore()
const { view } = useFeatures()
const on = computed(() => view('couriers') === 'on')
const { data } = useAsyncData(
  () => `order-returns:${props.orderId}`,
  async () => {
    if (!on.value) return []
    try {
      return (await call(useApi().GET('/orders/{order}/returns', { params: { ...inWorkspace(), path: { order: props.orderId } } }))).data ?? []
    } catch {
      return []
    }
  },
  { watch: [() => props.orderId, () => props.refreshKey, on, () => session.workspaceId], default: () => [] },
)
</script>

<template>
  <section v-if="data.length" class="rounded-card border border-line bg-surface p-4" aria-labelledby="order-returns">
    <h2 id="order-returns" class="text-title font-semibold">{{ t('order.page.returns') }}</h2>
    <ul class="mt-2 divide-y divide-line-soft">
      <li v-for="r in data" :key="r.id">
        <NuxtLink :to="{ path: '/orders/returns', query: { r: r.id } }" class="flex flex-wrap items-center gap-x-2 gap-y-1 py-2.5 hover:text-indigo">
          <span class="font-medium">{{ t(`returns.kind.${r.kind}`) }}</span>
          <span class="text-caption text-muted">{{ t(`returns.reason.${r.reason_code}`) }} · {{ when(r.created_at) }}</span>
          <UiChip class="ms-auto" :tone="returnTone(r.status)">{{ t(`returns.status.${r.status}`) }}</UiChip>
        </NuxtLink>
      </li>
    </ul>
  </section>
</template>
