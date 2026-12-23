<script setup lang="ts">
/** A return's photos (#197): private files behind the session, fetched one by one and shown as blobs; a tap opens one in full. */
const props = defineProps<{ returnId: string; photos: { n?: number }[] }>()
const { t } = useI18n()
const urls = ref<Record<number, string | null>>({})
let turn = 0
const release = () => { Object.values(urls.value).forEach((u) => u && URL.revokeObjectURL(u)); urls.value = {} }
watch(() => [props.returnId, props.photos.length], async () => {
  release()
  const mine = ++turn
  for (const { n } of props.photos) {
    if (!n) continue
    try {
      const file = await call(useApi().GET('/returns/{return}/photos/{n}', { params: { ...inWorkspace(), path: { return: props.returnId, n } }, parseAs: 'blob' }))
      if (mine !== turn) return
      urls.value = { ...urls.value, [n]: URL.createObjectURL(file as unknown as Blob) }
    } catch {
      if (mine === turn) urls.value = { ...urls.value, [n]: null }
    }
  }
}, { immediate: true })
onBeforeUnmount(() => { turn++; release() })
</script>

<template>
  <ul class="flex flex-wrap gap-1.5">
    <li v-for="p in photos" :key="p.n">
      <a v-if="urls[p.n!]" :href="urls[p.n!]!" target="_blank" rel="noopener" class="block"><img :src="urls[p.n!]!" :alt="t('returns.panel.photo', { n: p.n })" class="size-13 rounded-control border border-line object-cover"></a>
      <span v-else-if="urls[p.n!] === null" class="grid size-13 place-items-center rounded-control bg-surface-sunken text-muted" role="img" :aria-label="t('returns.panel.photo', { n: p.n })"><UiIcon name="alert" :size="16" /></span>
      <UiSkeleton v-else class="size-13" />
    </li>
  </ul>
</template>
