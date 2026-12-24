<script setup lang="ts">
import { addWords } from '../utils/social'

/**
 * A list of words or ids as removable chips, with a field that adds what is typed on Enter, a comma or leaving it.
 *
 *   <SettingsWords v-model="form.keywords" :label="t('…')" :hint="t('…')" :max="20" :max-length="60" />
 */
const props = withDefaults(defineProps<{ label: string; hint?: string; max: number; maxLength: number; disabled?: boolean; dir?: 'ltr' | 'auto'; pattern?: RegExp; placeholder?: string }>(), { hint: undefined, disabled: false, dir: 'auto', pattern: undefined, placeholder: undefined })
const words = defineModel<string[]>({ required: true })
const { t } = useI18n()
const typed = ref('')
const wrong = ref(false)
function add() {
  if (!typed.value.trim()) return
  const next = addWords(words.value, typed.value, props.max, props.maxLength).filter((w) => !props.pattern || words.value.includes(w) || props.pattern.test(w))
  wrong.value = next.length === words.value.length && !words.value.includes(typed.value.trim())
  words.value = next
  if (!wrong.value) typed.value = ''
}
watch(typed, (v) => { wrong.value = false; if (/[,،]/.test(v)) add() })
function back(e: KeyboardEvent) {
  if (!typed.value && words.value.length && !props.disabled) { e.preventDefault(); words.value = words.value.slice(0, -1) }
}
</script>

<template>
  <UiField v-slot="{ id, describedBy }" :label="label" :hint="hint" :error="wrong ? t('forms.invalid') : undefined">
    <div class="flex min-h-9 flex-wrap items-center gap-1.5 rounded-control border border-line-strong bg-surface p-1.5 focus-within:border-indigo focus-within:shadow-focus" :class="disabled ? 'bg-surface-sunken' : ''">
      <span v-for="w in words" :key="w" class="inline-flex max-w-full items-center gap-0.5 rounded-chip bg-surface-sunken ps-1.5 text-caption"><bdi class="truncate">{{ w }}</bdi>
        <button v-if="!disabled" type="button" class="relative grid size-5 place-items-center rounded-chip text-muted hover:text-ink" :aria-label="t('settingsUi.removeWord', { word: w })" @click="words = words.filter((x) => x !== w)"><UiIcon name="x" :size="12" /></button>
      </span>
      <input v-if="words.length < max" :id="id" v-model="typed" :aria-describedby="describedBy" :disabled="disabled" :dir="dir" :placeholder="placeholder ?? t('settingsUi.addWord')" class="min-w-20 flex-1 bg-transparent px-1 text-body outline-none max-md:text-base" @keydown.enter.prevent="add" @keydown.backspace="back" @blur="add">
    </div>
  </UiField>
</template>
