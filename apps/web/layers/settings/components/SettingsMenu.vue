<script setup lang="ts">
/**
 * The settings menu on a phone (X4): every section the member may open, grouped, with a search over their names.
 * From `md` the same sections are the side panel (SettingsSide), so this is only shown at /settings on a phone.
 */
const { t, locale } = useI18n()
const groups = useSettingsNav()
const session = useSessionStore()
const { active: numbers } = useWhatsAppNumbers()
const { meter } = useCostMeter()
/** What a section stands at, where the app already knows it (no request of its own for each line). */
const value = (id: string): string => {
  if (id === 'security') return session.user ? t(session.user.two_factor ? 'settingsUi.menu.twoStepOn' : 'settingsUi.menu.twoStepOff') : ''
  if (id === 'whatsapp') return numbers.value.length ? t('settingsUi.menu.numbers', { n: formatNumber(numbers.value.length, locale.value) }, numbers.value.length) : ''
  const percent = id === 'messageCosts' ? meter.value?.budget?.percent : null
  return percent == null ? '' : formatPercent(percent / 100, locale.value, 0)
}
const q = ref('')
const norm = (s: string) => s.toLocaleLowerCase().normalize('NFKD').replace(/[\u064B-\u0652\u0300-\u036f]/g, '')
const shown = computed(() => {
  const needle = norm(q.value.trim())
  if (!needle) return groups.value
  return groups.value
    .map((g) => ({ ...g, items: g.items.filter((i) => norm(t(`settingsNav.${i.id}`)).includes(needle) || norm(t(`settingsNav.groups.${g.id}`)).includes(needle)) }))
    .filter((g) => g.items.length > 0)
})
</script>

<template>
  <div class="flex flex-col pb-4">
    <div class="px-gutter pt-4 pb-1">
      <h1 class="font-display text-display font-bold tracking-tight">{{ t('nav.settings') }}</h1>
      <UiSearchField v-model="q" class="mt-3 w-full" :label="t('settingsUi.search')" :placeholder="t('settingsUi.search')" />
    </div>
    <nav :aria-label="t('settingsNav.label')">
      <section v-for="g in shown" :key="g.id" :aria-labelledby="`settings-menu-${g.id}`">
        <h2 :id="`settings-menu-${g.id}`" class="px-gutter pt-4 pb-1.5 text-caption font-semibold text-muted">{{ t(`settingsNav.groups.${g.id}`) }}</h2>
        <ul class="border-y border-line bg-surface">
          <li v-for="item in g.items" :key="item.id">
            <NuxtLink :to="item.to" class="flex min-h-12 items-center gap-3 px-gutter hover:bg-surface-hover">
              <UiIcon :name="item.icon" :size="20" class="shrink-0 text-muted" />
              <span class="min-w-0 flex-1 truncate">{{ t(`settingsNav.${item.id}`) }}</span>
              <span v-if="value(item.id)" class="shrink-0 text-caption text-muted">{{ value(item.id) }}</span>
              <UiFeatureMark v-if="item.mark" :state="item.mark" long />
              <UiIcon name="chevronRight" :size="16" class="shrink-0 text-muted" />
            </NuxtLink>
          </li>
        </ul>
      </section>
    </nav>
    <UiEmptyState v-if="!shown.length" variant="filtered" :title="t('settingsUi.noMatch', { q: q.trim() })" :body="t('settingsUi.noMatchBody')">
      <UiButton size="sm" variant="secondary" @click="q = ''">{{ t('settingsUi.clearSearch') }}</UiButton>
    </UiEmptyState>
  </div>
</template>
