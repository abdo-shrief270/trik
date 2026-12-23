<script setup lang="ts">
/**
 * The six-digit authenticator code: one real field (paste, autofill and screen readers work as for any field) drawn
 * over six boxes. Arabic-Indic digits typed on an Arabic keyboard are accepted. `complete` fires on the sixth digit.
 */
const props = withDefaults(defineProps<{ label: string; hideLabel?: boolean; hint?: string; error?: string; autofocus?: boolean }>(), { hideLabel: false, hint: undefined, error: undefined, autofocus: false })
const model = defineModel<string>({ default: '' })
const emit = defineEmits<{ complete: [code: string] }>()
const field = ref<HTMLInputElement | null>(null)
const focused = ref(false)
function onInput(e: Event) {
  const el = e.target as HTMLInputElement
  const clean = toWesternDigits(el.value).replace(/\D/g, '').slice(0, 6)
  el.value = clean
  const grew = clean.length > model.value.length
  model.value = clean
  if (grew && clean.length === 6) emit('complete', clean)
}
defineExpose({ focus: () => field.value?.focus() })
onMounted(() => { if (props.autofocus) nextTick(() => field.value?.focus()) })
</script>

<template>
  <UiField v-slot="{ id, describedBy: ids, invalid }" :label="label" :hint="hint" :error="error" :hide-label="hideLabel">
    <div class="relative w-full max-w-72" dir="ltr">
      <div class="grid grid-cols-6 gap-2" aria-hidden="true">
        <span
          v-for="i in 6" :key="i" class="grid h-11 place-items-center rounded-control border bg-surface text-h2 font-semibold"
          :class="focused && i - 1 === Math.min(model.length, 5) ? 'border-indigo shadow-focus' : invalid ? 'border-danger' : 'border-line-strong'"
        >{{ model[i - 1] ?? '' }}</span>
      </div>
      <input
        :id="id" ref="field" :value="model" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="12" :aria-describedby="ids" :aria-invalid="invalid"
        class="absolute inset-0 size-full cursor-text rounded-control bg-transparent text-transparent caret-transparent !outline-none selection:bg-transparent"
        @input="onInput" @focus="focused = true" @blur="focused = false"
      >
    </div>
  </UiField>
</template>
