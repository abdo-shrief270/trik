<script setup lang="ts">
/** One part of a new campaign: a numbered card whose number becomes a tick when the part is complete. */
defineProps<{ id: string; n: number; title: string; note?: string; done: boolean }>()
const { t, locale } = useI18n()
</script>

<template>
  <section class="rounded-card border border-line bg-surface p-4 max-md:border-0 max-md:p-0" :data-step="id" :aria-labelledby="`step-${id}`">
    <header class="mb-3 flex items-center gap-2.5">
      <span class="grid size-6 shrink-0 place-items-center rounded-pill text-caption font-semibold max-md:hidden" :class="done ? 'bg-success text-[var(--trik-color-white)]' : 'border border-line-strong text-muted'">
        <UiIcon v-if="done" name="check" :size="14" :label="t('campaigns.wizard.done')" /><template v-else>{{ formatNumber(n, locale) }}</template>
      </span>
      <h2 :id="`step-${id}`" tabindex="-1" class="text-title font-semibold outline-none max-md:text-h2">{{ title }}</h2>
      <p v-if="note" class="ms-auto text-caption text-muted max-md:hidden">{{ note }}</p>
    </header>
    <slot />
  </section>
</template>
