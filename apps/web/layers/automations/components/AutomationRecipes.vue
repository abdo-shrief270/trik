<script setup lang="ts">
import { automationError, recipeMissing, type AutomationRecipe } from '../utils/automations'

/**
 * The recipe library (W41): ready automations that open in the builder as a draft. Each says what starts it and whether its
 * message templates are approved here. `table`: the first screen of someone who has no automation yet (W61).
 */
const props = defineProps<{ category?: string | null; table?: boolean }>()
const { t, te, locale } = useI18n()
const session = useSessionStore()
const toast = useToast()
const { can } = usePermissions()
const { list, put } = useAutomations()
const { recipes, approved, error, refresh } = useRecipes()
const mayEdit = computed(() => can('automations.automations.manage') && !session.suspended)
const lang = computed(() => (locale.value === 'en' ? 'en' : 'ar') as 'ar' | 'en')
const shown = computed(() => (recipes.value ?? []).filter((r) => !props.category || r.category === props.category))
const used = (r: AutomationRecipe) => list.value.some((a) => a.recipe_key === r.key)
const words = (x: { ar?: string; en?: string }) => toWesternDigits(x[lang.value] || x.ar || x.en || '')
const starts = (r: AutomationRecipe) => (te(`automations.triggers.${r.trigger}.title`) ? t(`automations.triggers.${r.trigger}.title`) : '')
/** What the recipe sends that is not ready here: null when this member can't see templates. */
const missing = (r: AutomationRecipe) => (approved.value ? recipeMissing(r, lang.value, approved.value).length : null)
function state(r: AutomationRecipe): { tone: 'ok' | 'warn' | 'mute'; text: string } {
  if (!r.templates.length) return { tone: 'mute', text: t('automations.recipes.noTemplate') }
  const n = missing(r)
  if (n === 0) return { tone: 'ok', text: t('automations.recipes.approved') }
  return { tone: n === null ? 'mute' : 'warn', text: t(n === null ? 'automations.recipes.needs' : 'automations.recipes.toApprove', { n: formatNumber(n ?? r.templates.length, locale.value) }, n ?? r.templates.length) }
}

const installing = ref<string | null>(null)
async function use(r: AutomationRecipe) {
  if (installing.value) return
  installing.value = r.key
  try {
    const { data } = await call(useApi().POST('/automations/recipes/{key}/install', { params: { ...inWorkspace(), path: { key: r.key } }, body: { language: lang.value } }))
    put(data)
    toast.success(t('automations.recipes.installed'))
    await navigateTo(`/automations/${data.id}`)
  } catch (e) {
    toast.error(e instanceof ApiError ? t(automationError(e.problem)) : t('errors.generic'))
  } finally {
    installing.value = null
  }
}
</script>

<template>
  <section id="recipes" aria-labelledby="recipes-title" :class="table ? 'overflow-hidden rounded-card border border-line bg-surface' : ''">
    <header class="flex flex-wrap items-baseline gap-x-2.5" :class="table ? 'px-4 py-3' : 'mb-3'">
      <h2 id="recipes-title" tabindex="-1" class="text-title font-semibold outline-none">{{ t(table ? 'automations.recipes.start' : 'automations.recipes.title') }}</h2>
      <p class="text-caption text-muted">{{ t(table ? 'automations.recipes.startSub' : 'automations.recipes.sub') }}</p>
    </header>
    <UiErrorState v-if="error" compact :message="t('automations.recipes.failed')" @retry="refresh" />
    <UiSkeletonRows v-else-if="!recipes" :shape="table ? 'list' : 'cards'" :rows="4" :class="table ? 'px-4 pb-4' : ''" />

    <ul v-else-if="table" class="border-t border-line">
      <li v-for="r in shown" :key="r.key" class="flex items-center gap-4 border-b border-line-soft px-4 py-2.5 last:border-b-0">
        <span class="min-w-0 flex-1"><strong class="block font-semibold">{{ words(r.name) }}</strong><span class="block text-caption text-muted">{{ words(r.description) }}</span></span>
        <span class="w-44 shrink-0 text-soft max-desk:hidden">{{ starts(r) }}</span>
        <span class="w-40 shrink-0 max-md:hidden"><UiChip :tone="state(r).tone">{{ state(r).text }}</UiChip></span>
        <UiButton v-if="mayEdit" variant="secondary" size="sm" :loading="installing === r.key" :disabled="!!installing" :aria-label="t('automations.recipes.useOf', { name: words(r.name) })" data-use-recipe @click="use(r)">{{ t('automations.recipes.use') }}</UiButton>
      </li>
    </ul>

    <ul v-else class="grid gap-3 md:grid-cols-2 desk:grid-cols-4">
      <li v-for="r in shown" :key="r.key" class="flex flex-col rounded-card border border-line bg-surface p-3.5">
        <h3 class="font-semibold">{{ words(r.name) }}</h3>
        <p class="mt-1.5 flex-1 text-caption text-muted">{{ words(r.description) }}</p>
        <p class="mt-2 text-caption"><span class="text-muted">{{ t('automations.recipes.starts') }}</span> {{ starts(r) }}</p>
        <div class="mt-3 flex min-h-7 flex-wrap items-center justify-between gap-2">
          <UiChip :tone="state(r).tone">{{ state(r).text }}</UiChip>
          <span class="flex items-center gap-2">
            <UiChip v-if="used(r)" tone="ok" icon="check">{{ t('automations.recipes.inUse') }}</UiChip>
            <UiButton v-if="mayEdit && used(r)" icon="plus" variant="ghost" size="sm" :label="t('automations.recipes.againOf', { name: words(r.name) })" :loading="installing === r.key" :disabled="!!installing" @click="use(r)" />
            <UiButton v-else-if="mayEdit" variant="secondary" size="sm" :loading="installing === r.key" :disabled="!!installing" :aria-label="t('automations.recipes.useOf', { name: words(r.name) })" data-use-recipe @click="use(r)">{{ t('automations.recipes.useLong') }}</UiButton>
          </span>
        </div>
      </li>
    </ul>
    <p v-if="table && recipes" class="border-t border-line px-4 py-2.5 text-caption text-muted">{{ t('automations.recipes.nothingRuns') }}</p>
  </section>
</template>
