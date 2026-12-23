<script setup lang="ts">
/**
 * The end panel's content: what goes in UiFrame's `#aside` slot. A header (title, a line under it, actions and a
 * close button), then sections that scroll, then an optional footer of actions that stays put.
 *
 *   <template v-if="order" #aside>
 *     <UiEndPanel :title="`#${orderNo(order.number)} · ${order.customer}`" :subtitle="order.source" @close="order = null">
 *       <template #avatar><UiAvatar :name="order.customer" size="md" /></template>
 *       <UiEndPanelSection :title="t('order.risk')">…</UiEndPanelSection>
 *       <template #footer><UiButton size="sm">{{ t('order.confirm') }}</UiButton></template>
 *     </UiEndPanel>
 *   </template>
 *
 * The close button emits `close` (clear what is selected) and, when the panel is folded into a drawer or a sheet,
 * closes that too. `:closable="false"` for a panel that belongs to the page and never closes (a profile summary):
 * folded, it still gets the button. Slots: `avatar`, `actions` (icon buttons before the close), default, `footer`.
 */
const props = withDefaults(defineProps<{ title: string; subtitle?: string; closable?: boolean; level?: 2 | 3 }>(), { subtitle: undefined, closable: true, level: 2 })
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const frame = inject(UI_FRAME_ASIDE, null)
const showClose = computed(() => props.closable || frame?.folded.value)
function close() {
  frame?.close()
  emit('close')
}
</script>

<template>
  <div class="flex min-h-full flex-col">
    <header class="flex shrink-0 items-start gap-2.5 px-3.5 pt-3.5 pb-2.5">
      <slot name="avatar" />
      <div class="min-w-0 flex-1">
        <component :is="`h${level}`" class="truncate text-body font-semibold"><bdi>{{ title }}</bdi></component>
        <p v-if="subtitle || $slots.subtitle" class="truncate text-caption text-muted"><slot name="subtitle">{{ subtitle }}</slot></p>
      </div>
      <div class="flex shrink-0 items-center gap-0.5">
        <slot name="actions" />
        <UiButton v-if="showClose" icon="x" :label="t('ui.close')" variant="ghost" size="sm" @click="close" />
      </div>
    </header>
    <div class="flex min-h-0 flex-1 flex-col gap-2.5 px-3.5 pb-3.5"><slot /></div>
    <footer v-if="$slots.footer" class="sticky bottom-0 flex shrink-0 flex-wrap gap-2 border-t border-line bg-surface-page px-3.5 py-2.5"><slot name="footer" /></footer>
  </div>
</template>
