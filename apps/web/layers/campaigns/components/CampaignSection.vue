<script setup lang="ts">
/**
 * One numbered section of the new campaign page (W31): its number (a green tick once it is done), its title, a
 * word about it at the end, then the content. The title takes focus when its step is opened.
 */
defineProps<{ id: string; n: number; title: string; hint?: string; done?: boolean }>()
const { t, locale } = useI18n()
</script>

<template>
  <section class="rounded-card border border-line bg-surface p-4" :aria-labelledby="id">
    <div class="mb-3.5 flex items-center gap-2.5">
      <span class="grid size-6 shrink-0 place-items-center rounded-pill text-caption font-semibold tabular-nums" :class="done ? 'bg-success-bg text-success' : 'border border-line-strong text-muted'">
        <UiIcon v-if="done" name="check" :size="14" :label="t('campaigns.wizard.done')" />
        <template v-else>{{ formatNumber(n, locale) }}</template>
      </span>
      <h2 :id="id" tabindex="-1" class="min-w-0 flex-1 text-title font-semibold outline-none">{{ title }}</h2>
      <p v-if="hint" class="text-caption text-muted max-md:hidden">{{ hint }}</p>
    </div>
    <slot />
  </section>
</template>
