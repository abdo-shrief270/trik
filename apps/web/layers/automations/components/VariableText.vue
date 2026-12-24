<script setup lang="ts">
/** A text a message or a note is made from, with buttons that put the customer's name or the order's number where the caret is. */
const props = withDefaults(defineProps<{ label: string; variables: string[]; hint?: string; error?: string; rows?: number; maxlength?: number; disabled?: boolean; dir?: 'rtl' | 'ltr' | 'auto'; single?: boolean }>(), { hint: undefined, error: undefined, rows: 4, maxlength: undefined, disabled: false, dir: 'auto', single: false })
const model = defineModel<string>({ default: '' })
const { t } = useI18n()
const root = ref<HTMLElement | null>(null)
async function put(v: string) {
  const el = root.value?.querySelector<HTMLTextAreaElement | HTMLInputElement>('textarea, input')
  const token = `{{${v}}}`
  const [from, to] = el ? [el.selectionStart ?? model.value.length, el.selectionEnd ?? model.value.length] : [model.value.length, model.value.length]
  model.value = model.value.slice(0, from) + token + model.value.slice(to)
  await nextTick()
  el?.focus()
  el?.setSelectionRange(from + token.length, from + token.length)
}
</script>

<template>
  <div ref="root">
    <UiInput v-if="single" v-model="model" :label="label" :hint="hint" :error="error" :maxlength="maxlength" :dir="dir" :disabled="disabled" autocomplete="off" />
    <UiTextarea v-else v-model="model" :label="label" :hint="hint" :error="error" :rows="rows" :maxlength="maxlength" :dir="dir" :disabled="disabled" />
    <p v-if="!disabled && props.variables.length" class="mt-1.5 flex flex-wrap gap-1" role="group" :aria-label="t('automations.variables.insert')">
      <button v-for="v in props.variables" :key="v" type="button" class="relative rounded-chip bg-surface-sunken px-1.5 text-caption text-soft hit-44 hover:bg-indigo-soft hover:text-indigo-strong" @click="put(v)">+ {{ t(`automations.variables.${v.replace('.', '_')}`) }}</button>
    </p>
  </div>
</template>
