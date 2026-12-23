<script setup lang="ts">
/** The keyboard shortcuts of the work screens (`?`, or Help › Keyboard shortcuts). The list is SHORTCUT_GROUPS. */
const open = useShortcutsSheet()
const { t } = useI18n()
</script>

<template>
  <UiModal v-model="open" :title="t('shortcuts.title')" size="lg">
    <p class="text-caption text-muted">{{ t('shortcuts.sub') }}</p>
    <div class="mt-3 md:columns-2 md:gap-8">
    <section v-for="g in SHORTCUT_GROUPS" :key="g.id" class="mb-5 break-inside-avoid" :aria-label="t(`shortcuts.${g.id}.title`)">
      <h3 class="text-caption font-semibold text-muted">{{ t(`shortcuts.${g.id}.title`) }}</h3>
      <dl class="mt-1 divide-y divide-line-soft">
        <div v-for="s in g.items" :key="s.id" class="flex items-center justify-between gap-4 py-1.5">
          <dt class="text-body">{{ t(`shortcuts.${g.id}.${s.id}`) }}</dt>
          <dd class="flex shrink-0 items-center gap-1" dir="ltr">
            <UiKbd v-for="k in s.keys" :key="k">{{ k }}</UiKbd>
          </dd>
        </div>
      </dl>
    </section>
    </div>
  </UiModal>
</template>
