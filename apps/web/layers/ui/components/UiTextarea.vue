<script setup lang="ts">
/**
 * A labelled multi-line field, like UiInput. With `maxlength` it shows a live "12 / 500" counter (Western digits).
 *
 *   <UiTextarea v-model="note" :label="t('x.note')" :rows="4" :maxlength="500" :hint="t('x.noteHint')" />
 */
const props = withDefaults(
  defineProps<{
    label: string
    hint?: string
    error?: string
    rows?: number
    maxlength?: number
    placeholder?: string
    dir?: 'ltr' | 'rtl' | 'auto'
    required?: boolean
    disabled?: boolean
    readonly?: boolean
    hideLabel?: boolean
  }>(),
  { hint: undefined, error: undefined, rows: 3, maxlength: undefined, placeholder: undefined, dir: undefined, required: false, disabled: false, readonly: false, hideLabel: false },
)
const model = defineModel<string>({ default: '' })
const { locale } = useI18n()
const counter = computed(() => (props.maxlength ? `${formatNumber([...model.value].length, locale.value)} / ${formatNumber(props.maxlength, locale.value)}` : ''))

const area = ref<HTMLTextAreaElement | null>(null)
defineExpose({ focus: () => area.value?.focus() })
</script>

<template>
  <UiField :label="label" :hint="hint" :error="error" :hide-label="hideLabel">
    <template v-if="$slots.help" #help><slot name="help" /></template>
    <template #default="{ id, describedBy: ids, invalid }">
      <textarea
        :id="id"
        ref="area"
        v-model="model"
        :rows="rows"
        :maxlength="maxlength"
        :placeholder="placeholder"
        :dir="dir"
        :required="required"
        :disabled="disabled"
        :readonly="readonly"
        :aria-invalid="invalid"
        :aria-describedby="ids"
        class="min-h-9 w-full resize-y rounded-control border bg-surface px-2.5 py-1.5 text-body transition-[border-color,box-shadow] duration-fast outline-none placeholder:text-muted read-only:bg-surface-sunken read-only:text-muted focus:border-indigo focus:shadow-focus disabled:cursor-not-allowed disabled:bg-surface-sunken max-md:min-h-11 max-md:text-base"
        :class="error ? 'border-danger' : 'border-line-strong'"
      />
      <!-- Not a live region: it changes on every key. The browser enforces maxlength. -->
      <p v-if="counter" class="-mt-0.5 text-end text-caption text-muted tabular-nums" dir="ltr" aria-hidden="true">{{ counter }}</p>
    </template>
  </UiField>
</template>
