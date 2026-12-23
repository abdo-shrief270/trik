<script setup lang="ts">
/**
 * The page around what a shop's customer sees (paying, following an order): the shop's name and what this is about,
 * the language, the content in one narrow column, and a small Trik line at the end. No app shell, no 3D, no images:
 * it is opened from a chat, on any phone. `status` other than `ready` is drawn here, the same for every such page.
 */
const props = defineProps<{ status: 'loading' | 'ready' | 'missing' | 'busy' | 'failed'; store?: string; about?: string; by: string; retrying?: boolean }>()
defineEmits<{ retry: [] }>()
const { t, locale, locales, setLocale } = useI18n()
const other = computed(() => locales.value.find((l) => l.code !== locale.value))
const waiting = useDelayedLoading(() => props.status === 'loading')
// the address holds a secret: it never travels to the next page
useHead({ meta: [{ name: 'referrer', content: 'no-referrer' }, { name: 'robots', content: 'noindex, nofollow' }] })
</script>

<template>
  <div class="flex min-h-dvh flex-col bg-surface-page">
    <header class="border-b border-line bg-surface">
      <div class="mx-auto flex min-h-16 w-full max-w-md items-center gap-2.5 px-4 py-2.5">
        <template v-if="status === 'ready' && store">
          <UiAvatar :name="store" size="md" square />
          <div class="min-w-0 flex-1">
            <p class="truncate font-semibold">{{ store }}</p>
            <p class="truncate text-caption text-muted">{{ about }}</p>
          </div>
        </template>
        <UiButton v-if="other" variant="ghost" size="sm" icon="globe" class="-me-2 ms-auto" @click="setLocale(other.code)"><span :lang="other.code">{{ other.name }}</span></UiButton>
      </div>
    </header>

    <main id="main" class="mx-auto flex w-full max-w-md flex-1 flex-col px-4 py-5" :aria-busy="status === 'loading'">
      <div v-if="status === 'loading'" role="status">
        <span class="sr-only">{{ t('shopper.loading') }}</span>
        <div v-if="waiting" class="space-y-4"><UiSkeleton class="h-8 w-2/3" /><UiSkeleton class="h-40 !rounded-card" /><UiSkeleton class="h-11" /></div>
      </div>
      <div v-else-if="status !== 'ready'" class="flex flex-1 flex-col items-center justify-center py-10 text-center">
        <span class="grid size-12 place-items-center rounded-pill bg-surface-sunken text-soft"><UiIcon :name="status === 'missing' ? 'link' : 'offline'" :size="22" /></span>
        <h1 class="mt-4 font-display text-h1 font-bold">{{ t(status === 'missing' ? 'shopper.missingTitle' : 'shopper.failedTitle') }}</h1>
        <p class="mt-2 max-w-xs text-muted" role="alert">{{ t(status === 'missing' ? 'shopper.missingBody' : status === 'busy' ? 'shopper.busyBody' : 'shopper.failedBody') }}</p>
        <UiButton v-if="status !== 'missing'" size="lg" variant="secondary" class="mt-5" :loading="retrying" @click="$emit('retry')">{{ t('shopper.retry') }}</UiButton>
      </div>
      <slot v-else />
    </main>

    <footer class="flex items-center justify-center gap-1.5 px-4 pt-2 pb-6 text-caption text-muted">
      <template v-if="status === 'ready'">{{ by }}</template><BrandMark tone="tile" :size="16" /><span>{{ t('brand.name') }}</span>
    </footer>
  </div>
</template>
