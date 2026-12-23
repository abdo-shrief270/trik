<script setup lang="ts">
/**
 * The 6-digit code of two-step sign-in, drawn as six boxes (A5). There is one real field over them, so a phone's
 * "code from messages", a password manager and a paste ("391 204") all work, and a screen reader meets one labelled
 * field and not six. Digits typed on an Arabic keyboard become Western ones.
 *
 *   <CodeInput ref="codeInput" v-model="code" :label="t('twoFactor.code')" :error="codeError" />
 */
defineProps<{ label: string; error?: string }>()
const model = defineModel<string>({ default: '' })
const input = ref<HTMLInputElement | null>(null)
const focused = ref(false)
const current = computed(() => Math.min(model.value.length, CODE_LENGTH - 1))

function onInput(e: Event) {
  const field = e.target as HTMLInputElement
  const digits = codeDigits(field.value)
  model.value = digits
  // what was not a digit leaves the field too, also when the model did not change (`model` itself reads the old code until the parent has drawn)
  field.value = digits
}
// The boxes have no caret to place: what is typed always goes at the end.
function toEnd() {
  const end = input.value?.value.length ?? 0
  input.value?.setSelectionRange(end, end)
}
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <UiField :label="label" :error="error">
    <template #default="{ id, describedBy: ids, invalid }">
      <div class="relative" dir="ltr">
        <div class="flex gap-2" aria-hidden="true">
          <span
            v-for="i in CODE_LENGTH"
            :key="i"
            class="grid h-13 min-w-0 flex-1 place-items-center rounded-card border bg-surface text-kpi font-semibold tabular-nums"
            :class="[error ? 'border-danger' : focused && current === i - 1 ? 'border-indigo' : 'border-line-strong', focused && current === i - 1 ? 'shadow-focus' : '']"
          >{{ model[i - 1] ?? '' }}</span>
        </div>
        <input
          :id="id"
          ref="input"
          :value="model"
          type="text"
          inputmode="numeric"
          autocomplete="one-time-code"
          autocapitalize="off"
          spellcheck="false"
          required
          :aria-invalid="invalid"
          :aria-describedby="ids"
          class="absolute inset-0 size-full cursor-text rounded-card bg-transparent text-base text-transparent caret-transparent opacity-0 outline-none"
          @input="onInput"
          @focus="focused = true; toEnd()"
          @click="toEnd"
          @blur="focused = false"
        >
      </div>
    </template>
  </UiField>
</template>
