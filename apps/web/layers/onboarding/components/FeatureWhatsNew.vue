<script setup lang="ts">
import { featurePage, sinceDay, type WhatsNewItem } from '../utils/featurePages'

/**
 * "What's new" beside a feature that was just turned on (W61): the features turned on for this shop, newest first,
 * each with its date from the API. The end panel on a desktop; with `card`, a card inside the page (the phone
 * drawing). The page's own feature comes first and takes the page's buttons in the default slot:
 *
 *   <FeatureWhatsNew feature="automations" :items="intro.items.value" @close="intro.closePanel()">
 *     <UiButton size="sm" @click="tab = 'recipes'">{{ t('automations.seeRecipes') }}</UiButton>
 *   </FeatureWhatsNew>
 */
const props = defineProps<{ feature: string; items: WhatsNewItem[]; card?: boolean }>()
const emit = defineEmits<{ close: [] }>()
const { t, te, locale } = useI18n()

const rows = computed(() => {
  const mine = props.items.filter((i) => i.feature === props.feature)
  return [...mine, ...props.items.filter((i) => i.feature !== props.feature)].map((i) => {
    const page = featurePage(i.feature)
    const name = page.name ? t(page.name) : te(`featurePage.names.${i.feature}`) ? t(`featurePage.names.${i.feature}`) : t('featurePage.names.general')
    const day = sinceDay(i.since)
    return {
      ...i,
      name,
      own: i.feature === props.feature,
      to: page.to,
      title: i.feature === props.feature ? t('featurePage.whatsNew.on', { name }) : name,
      body: te(`featurePage.whatsNew.items.${i.feature}`) ? t(`featurePage.whatsNew.items.${i.feature}`) : t('featurePage.whatsNew.items.general'),
      date: day === 'date' ? formatDate(i.since, locale.value, 'short') : t(`featurePage.whatsNew.${day}`),
    }
  })
})
</script>

<template>
  <component :is="card ? 'section' : 'div'" :class="card ? 'rounded-card border border-line bg-surface p-3.5' : 'flex h-full flex-col'">
    <header class="flex items-center justify-between gap-3" :class="card ? '' : 'px-3.5 pt-3.5'">
      <h2 class="text-title font-semibold">{{ card ? t('featurePage.whatsNew.inTrik') : t('featurePage.whatsNew.title') }}</h2>
      <button v-if="!card" type="button" class="relative -me-1.5 grid size-7 place-items-center rounded-control text-muted hit-44 hover:bg-surface-hover hover:text-ink" :aria-label="t('ui.close')" @click="emit('close')">
        <UiIcon name="x" :size="16" />
      </button>
    </header>
    <div :class="card ? 'mt-1' : 'px-3.5 pb-3.5 pt-2.5'">
      <ul :class="card ? '' : 'rounded-card border border-line bg-surface px-3.5'" :aria-label="t('featurePage.whatsNew.list')">
        <li v-for="row in rows" :key="row.feature" class="border-b border-line-soft py-3 last:border-b-0">
          <div class="flex items-start justify-between gap-3">
            <p class="flex min-w-0 items-start gap-2 font-semibold">
              <span v-if="row.unread" class="mt-2 size-2 shrink-0 rounded-pill bg-indigo" role="img" :aria-label="t('featurePage.whatsNew.unread')" />
              <span class="min-w-0 break-words">{{ row.title }}</span>
            </p>
            <span class="shrink-0 text-caption text-muted">{{ row.date }}</span>
          </div>
          <p class="mt-0.5 text-caption text-muted">{{ row.body }}</p>
          <div v-if="row.own && $slots.default" class="mt-2.5 flex flex-wrap gap-2"><slot /></div>
          <NuxtLink v-else-if="!row.own && row.to" :to="row.to" class="mt-1 inline-block text-caption text-indigo hover:underline">{{ t('featurePage.whatsNew.open', { name: row.name }) }}</NuxtLink>
        </li>
      </ul>
      <p class="mt-3 text-caption text-muted" :class="card ? '' : 'px-0.5'">{{ t('featurePage.whatsNew.once') }}</p>
    </div>
  </component>
</template>
