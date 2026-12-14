<script setup lang="ts">
/** The keyboard shortcuts of the work screens (`?`, or Help › Keyboard shortcuts). The list is SHORTCUT_GROUPS. */
const open = useShortcutsSheet()
const { t } = useI18n()
</script>

<template>
  <UiModal v-model="open" :title="t('shortcuts.title')">
    <p class="text-sm text-muted">{{ t('shortcuts.sub') }}</p>
    <section v-for="g in SHORTCUT_GROUPS" :key="g.id" class="mt-5" :aria-label="t(`shortcuts.${g.id}.title`)">
      <h3 class="text-sm font-semibold text-muted">{{ t(`shortcuts.${g.id}.title`) }}</h3>
      <dl class="mt-1 divide-y divide-line">
        <div v-for="s in g.items" :key="s.id" class="flex items-center justify-between gap-4 py-2">
          <dt class="text-body">{{ t(`shortcuts.${g.id}.${s.id}`) }}</dt>
          <dd class="flex shrink-0 items-center gap-1" dir="ltr">
            <kbd v-for="k in s.keys" :key="k" class="min-w-7 rounded-md border border-line-strong bg-paper px-1.5 py-0.5 text-center font-sans text-sm font-semibold">{{ k }}</kbd>
          </dd>
        </div>
      </dl>
    </section>
  </UiModal>
</template>
