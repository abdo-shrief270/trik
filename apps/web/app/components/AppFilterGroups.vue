<script setup lang="ts">
import type { FilterGroup } from './AppFilterPanel.vue'

/** The collapsible groups of AppFilterPanel (queue, status…): one choice across all groups, with counts. */
defineProps<{ groups: FilterGroup[] }>()
const selected = defineModel<string>({ default: '' })
const { t, locale } = useI18n()
const collapsed = ref<Record<string, boolean>>({})
</script>

<template>
  <div>
    <section v-for="g in groups" :key="g.id" class="mt-2">
      <button
        type="button"
        class="flex min-h-9 w-full items-center gap-1.5 rounded-control px-2 py-1.5 text-sm font-semibold text-muted hover:text-ink"
        :aria-expanded="!collapsed[g.id]"
        @click="collapsed[g.id] = !collapsed[g.id]"
      >
        <UiIcon name="chevronDown" :size="16" class="transition-transform duration-fast" :class="{ '-rotate-90 rtl:rotate-90': collapsed[g.id] }" />
        {{ g.label }}
      </button>
      <ul v-show="!collapsed[g.id]" class="mt-1 space-y-0.5">
        <li v-for="item in g.items" :key="item.id">
          <button
            type="button"
            class="flex min-h-10 w-full items-center justify-between gap-2 rounded-control px-3 py-2 text-start text-body transition-colors duration-fast max-lg:min-h-11"
            :class="selected === item.id ? 'bg-indigo-soft font-semibold text-indigo-strong' : 'hover:bg-paper'"
            :aria-current="selected === item.id ? 'true' : undefined"
            @click="selected = item.id"
          >
            <span class="truncate">{{ item.label }}</span>
            <span v-if="item.count !== undefined" class="text-sm tabular-nums" :class="item.tone === 'danger' ? 'font-semibold text-danger' : 'text-muted'">
              <span class="sr-only">{{ t('ui.count') }}: </span>{{ formatNumber(item.count, locale) }}
            </span>
          </button>
        </li>
      </ul>
    </section>
  </div>
</template>
