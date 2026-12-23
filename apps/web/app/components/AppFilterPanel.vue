<script lang="ts">
/**
 * The filters of the helpdesk layout (inbox, orders, confirmations): collapsible groups with counts, then the
 * page's own filters in the default slot.
 *
 * From `lg` it is the side column. Below `lg` it is a sheet (bottom sheet on phones, a drawer from `md`) that the
 * page opens with an AppFilterButton showing how many filters are on. A page with a wide table passes `from="2xl"`
 * (to both), so the table gets the room on laptops and the column only appears on large screens:
 *
 *   <AppFilterPanel v-model="stage" v-model:open="filtersOpen" :title="t('nav.orders')" :groups="groups" :count="n" @clear="reset">…</AppFilterPanel>
 *   …
 *   <AppFilterButton :count="n" @click="filtersOpen = true" />
 *
 * Filters apply as they change; the sheet's button only closes it. `heading-tag="h1"` makes the column's title the
 * page's `h1` (below the breakpoint the page shows its own).
 */
export interface FilterItem { id: string; label: string; count?: number; tone?: 'danger' | 'indigo' }
export interface FilterGroup { id: string; label: string; items: FilterItem[] }
</script>

<script setup lang="ts">
const props = withDefaults(defineProps<{ title: string; groups: FilterGroup[]; headingTag?: 'h1' | 'h2'; count?: number; from?: 'lg' | '2xl' }>(), { headingTag: 'h2', count: 0, from: 'lg' })
defineEmits<{ clear: [] }>()
const selected = defineModel<string>({ default: '' })
const open = defineModel<boolean>('open', { default: false })
const { t } = useI18n()
const desktop = useBreakpoint(props.from)
watch(desktop, (wide) => wide && (open.value = false))
</script>

<template>
  <aside v-if="desktop" class="flex w-side shrink-0 flex-col border-e border-line bg-surface-page" :aria-label="title">
    <header class="flex h-topbar items-center justify-between gap-2 px-4">
      <component :is="headingTag" class="text-title font-semibold">{{ title }}</component>
      <slot name="action" />
    </header>
    <div class="flex-1 overflow-y-auto px-2.5 pb-4">
      <AppFilterGroups v-model="selected" :groups="groups" />
      <slot />
    </div>
  </aside>
  <UiSheet v-else v-model="open" :title="t('shell.filters.title')">
    <div v-if="$slots.action" class="mb-2 px-2"><slot name="action" /></div>
    <AppFilterGroups v-model="selected" :groups="groups" />
    <slot />
    <template #footer>
      <UiButton v-if="count" variant="ghost" @click="$emit('clear')">{{ t('ui.filters.clear') }}</UiButton>
      <UiButton @click="open = false">{{ t('shell.filters.done') }}</UiButton>
    </template>
  </UiSheet>
</template>
