<script setup lang="ts">
/** The footer of the signed-out pages. `short` (one card on a page): the year, the status page, privacy and help. */
const props = withDefaults(defineProps<{ short?: boolean }>(), { short: false })
const { t } = useI18n()
const links = useSiteLinks()
const year = new Date().getFullYear()
const items = computed(() => [
  { id: 'help', href: links.help.value },
  ...(links.status.value ? [{ id: 'status', href: links.status.value }] : []),
  { id: 'privacy', href: links.privacy.value },
  ...(props.short ? [] : [{ id: 'terms', href: links.terms.value }]),
])
</script>

<template>
  <footer class="flex flex-wrap items-center gap-x-4 gap-y-3 text-caption text-muted max-sm:justify-center">
    <span v-if="short">{{ t('auth.footer.rights', { year: String(year) }) }}</span>
    <nav :aria-label="t('auth.footer.label')">
      <ul class="flex flex-wrap gap-x-4 gap-y-3">
        <li v-for="item in items" :key="item.id">
          <a :href="item.href" target="_blank" rel="noopener" class="relative hit-44 hover:text-ink hover:underline">{{ t(`auth.footer.${item.id}`) }}<span class="sr-only">{{ t('ui.newTab') }}</span></a>
        </li>
      </ul>
    </nav>
  </footer>
</template>
