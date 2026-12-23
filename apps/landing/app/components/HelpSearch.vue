<script setup lang="ts">
/**
 * Search over the guides' titles, headings and text. The index is built from docs/guides with the site
 * (modules/help) and loaded on first use; the matching runs in the browser (utils/help.ts), nothing is sent anywhere.
 */
const { t } = useI18n()
const { lang, guideLink } = useHelp()

const query = defineModel<string>({ default: '' })
const index = shallowRef<HelpSearchIndex | null>(null)
const failed = ref(false)
let loading: Promise<void> | null = null

function load() {
  loading ??= loadHelpSearch(lang.value)
    .then((entries) => { index.value = prepareHelpSearch(entries) })
    .catch(() => { failed.value = true })
  return loading
}

const active = computed(() => query.value.trim().length > 0)
const results = computed(() => (index.value && active.value ? searchHelp(index.value, query.value) : []))
watch(active, (on) => on && load())

// One stable sentence per search for screen readers, said after typing pauses.
const announced = ref('')
watchDebounced([results, active, index], () => {
  announced.value = active.value && index.value ? t('help.search.count', { n: results.value.length }, results.value.length) : ''
}, { debounce: 500 })
</script>

<template>
  <div>
    <form role="search" class="relative" @submit.prevent>
      <label for="help-search" class="sr-only">{{ t('help.search.label') }}</label>
      <svg class="pointer-events-none absolute start-4 top-1/2 size-[18px] -translate-y-1/2 text-muted" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7" /><path d="M20 20l-3.5-3.5" /></svg>
      <input
        id="help-search"
        v-model="query"
        type="search"
        autocomplete="off"
        enterkeyhint="search"
        :placeholder="t('help.search.placeholder')"
        class="h-13 w-full rounded-card border border-outline bg-surface ps-11.5 pe-12 text-[16px] text-text placeholder:text-muted focus:border-indigo focus:shadow-focus focus:outline-none [&::-webkit-search-cancel-button]:hidden"
        @focus="load"
      >
      <button v-if="active" type="button" class="absolute end-1 top-1/2 grid size-11 -translate-y-1/2 place-items-center rounded-control text-muted hover:text-text" :aria-label="t('help.search.clear')" @click="query = ''">
        <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
      </button>
    </form>
    <p class="sr-only" role="status">{{ announced }}</p>

    <section v-if="active" class="mt-5" :aria-label="t('help.search.label')">
      <p v-if="failed" class="text-muted">{{ t('help.search.failed') }}</p>
      <p v-else-if="!index" class="text-muted">{{ t('help.search.loading') }}</p>
      <div v-else-if="!results.length">
        <p class="font-semibold">{{ t('help.search.none', { q: query.trim() }) }}</p>
        <p class="mt-1 text-muted">{{ t('help.search.noneHint') }}</p>
      </div>
      <template v-else>
        <p class="text-sm font-semibold text-muted" aria-hidden="true">{{ t('help.search.count', { n: results.length }, results.length) }}</p>
        <ol class="card mt-3 divide-y divide-line overflow-hidden">
          <li v-for="r in results" :key="`${r.slug}#${r.sectionId}`">
            <NuxtLink :to="guideLink(r.slug, r.sectionId)" class="block px-4 py-3 transition-colors hover:bg-surface-hover focus-visible:bg-surface-selected">
              <span class="block font-semibold">{{ r.heading || r.title }}</span>
              <span v-if="r.heading" class="mt-0.5 block text-sm font-medium text-indigo">{{ t('help.search.in', { guide: r.title }) }}</span>
              <span class="mt-1 block text-[15px] text-muted">{{ r.snippet }}</span>
            </NuxtLink>
          </li>
        </ol>
      </template>
    </section>
  </div>
</template>
