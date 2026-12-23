<script setup lang="ts">
/**
 * Light, dark, or "same as my device": the person's theme on this device. It applies at once, with no reload, and
 * the next visit starts in it with no flash (useTheme).
 *
 *   <UiThemePicker />
 *
 * `compact` shows icons only (each with its name for screen readers): the phone "More" sheet, a page's top bar.
 * `menu`: inside a UiMenu (the account menu), where the three are menu items the menu's own arrow keys reach.
 */
const props = withDefaults(defineProps<{ compact?: boolean; block?: boolean; menu?: boolean }>(), { compact: false, block: false, menu: false })
const { t } = useI18n()
const { choice, set } = useTheme()
const icons = { light: 'sun', dark: 'moon', device: 'monitor' } as const
const model = computed({ get: () => choice.value, set: (v) => set(v as ThemeChoice) })
const refs = ref<HTMLButtonElement[]>([])
function onKey(e: KeyboardEvent, i: number) {
  if (props.menu) return
  const to = rovingIndex(e.key, i, THEME_CHOICES.length, { rtl: getComputedStyle(e.currentTarget as HTMLElement).direction === 'rtl' })
  if (to < 0) return
  e.preventDefault()
  model.value = THEME_CHOICES[to]!
  refs.value[to]?.focus()
}
</script>

<template>
  <div :role="menu ? 'group' : 'radiogroup'" :aria-label="t('ui.theme.label')" class="inline-flex max-w-full gap-0.5 rounded-control bg-surface-sunken p-0.5" :class="block ? 'flex w-full' : 'self-start'">
    <button
      v-for="(c, i) in THEME_CHOICES"
      :key="c"
      ref="refs"
      type="button"
      :role="menu ? 'menuitemradio' : 'radio'"
      :aria-checked="model === c"
      :aria-label="compact ? t(`ui.theme.${c}`) : undefined"
      :title="compact ? t(`ui.theme.${c}`) : undefined"
      :tabindex="!menu && model === c ? 0 : -1"
      class="relative inline-flex h-8 min-w-0 items-center justify-center gap-1.5 rounded-chip px-2.5 font-medium whitespace-nowrap transition-colors duration-fast hit-44 max-md:h-10"
      :class="[block ? 'flex-1' : '', model === c ? 'bg-surface text-ink shadow-1' : 'text-muted hover:text-ink']"
      @click="model = c"
      @keydown="onKey($event, i)"
    >
      <UiIcon :name="icons[c]" :size="15" /><span v-if="!compact" class="truncate">{{ t(`ui.theme.${c}`) }}</span>
    </button>
  </div>
</template>
