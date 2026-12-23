<script setup lang="ts">
/** What's new in Trik (A11), opened from Help: a panel at the reading end, a sheet on a phone. The layout renders it once. */
const { t, locale } = useI18n()
const { open, entries } = useWhatsNew()
const lang = computed(() => (locale.value === 'en' ? 'en' : 'ar'))
const fresh = computed(() => entries.value.filter((e) => e.unread).length)
// "Show me" opens a page of this app only, whatever the entry holds
const inside = (link: string | null) => (link && safeNext(link, '') ? link : null)
</script>

<template>
  <UiSheet v-model="open" :title="t('shell.help.whatsNew')">
    <p class="text-caption text-muted">{{ fresh ? t('shell.whatsNew.since', { n: formatNumber(fresh, locale) }, fresh) : t('shell.whatsNew.none') }}</p>
    <ul class="mt-1 divide-y divide-line-soft">
      <li v-for="e in entries" :key="e.id" class="py-3">
        <p class="flex items-center gap-1.5 text-caption text-muted">
          <UiChip :tone="WHATS_NEW_TONE[e.kind]">{{ t(`shell.whatsNew.kinds.${e.kind}`) }}</UiChip>
          <span class="min-w-0 flex-1"><bdi>{{ formatDate(e.published_at, locale) }}</bdi><template v-if="e.version"> · <bdi dir="ltr">{{ e.version }}</bdi></template></span>
          <span v-if="e.unread" class="size-2 rounded-pill bg-indigo" role="img" :aria-label="t('shell.whatsNew.unread')" />
        </p>
        <h3 class="mt-1.5 font-semibold break-words">{{ e.title[lang] }}</h3>
        <p class="mt-0.5 text-caption break-words whitespace-pre-line text-muted">{{ e.body[lang] }}</p>
        <NuxtLink v-if="inside(e.link)" :to="inside(e.link)!" class="relative mt-1.5 inline-block text-caption text-indigo hit-44 hover:underline" @click="open = false">{{ t('shell.whatsNew.show') }}<span class="sr-only">: {{ e.title[lang] }}</span></NuxtLink>
      </li>
    </ul>
  </UiSheet>
</template>
