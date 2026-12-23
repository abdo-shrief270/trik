<script setup lang="ts">
/**
 * A labelled text field with hint and error, wired for screen readers (label, aria-describedby, aria-invalid).
 * `type="password"` gets a show/hide toggle. `prefix` / `suffix` show a unit inside the field (always LTR text such
 * as "EGP" or "+20" should be passed as is; it sits at the reading start / end).
 *
 *   <UiInput v-model="name" :label="t('x.name')" :error="errors.name" required />
 *   <UiInput v-model="price" type="number" inputmode="decimal" :label="t('x.price')" suffix="EGP" dir="ltr" />
 *
 * The model is always a string (also for `type="number"`): parse it where you validate it, and run typed digits
 * through `toWesternDigits()` first if the field accepts Arabic keyboards.
 */
const props = withDefaults(
  defineProps<{
    label: string
    type?: 'text' | 'email' | 'password' | 'tel' | 'search' | 'url' | 'number'
    hint?: string
    error?: string
    autocomplete?: string
    dir?: 'ltr' | 'rtl' | 'auto'
    required?: boolean
    disabled?: boolean
    readonly?: boolean
    inputmode?: 'text' | 'numeric' | 'decimal' | 'email' | 'tel' | 'url' | 'search'
    placeholder?: string
    prefix?: string
    suffix?: string
    min?: number | string
    max?: number | string
    step?: number | string
    maxlength?: number | string
    hideLabel?: boolean
    /** The id of an element outside the field that also describes it (see UiField). */
    describedby?: string
  }>(),
  {
    type: 'text', hint: undefined, error: undefined, autocomplete: undefined, dir: undefined, required: false, disabled: false, readonly: false,
    inputmode: undefined, placeholder: undefined, prefix: undefined, suffix: undefined, min: undefined, max: undefined, step: undefined,
    maxlength: undefined, hideLabel: false, describedby: undefined,
  },
)
const model = defineModel<string>({ default: '' })

const { t } = useI18n()
const reveal = ref(false)
const inputType = computed(() => (props.type === 'password' && reveal.value ? 'text' : props.type))
const slots = useSlots() // outside the computed: useSlots() needs the component instance, which a later re-evaluation does not have
const adorned = computed(() => !!props.prefix || !!props.suffix || !!slots.prefix || !!slots.suffix)

const input = ref<HTMLInputElement | null>(null)
defineExpose({ focus: () => input.value?.focus() })
</script>

<template>
  <UiField :label="label" :hint="hint" :error="error" :hide-label="hideLabel" :describedby="describedby">
    <template v-if="$slots.help" #help><slot name="help" /></template>
    <template #default="{ id, describedBy: ids, invalid }">
      <div
        class="relative flex h-9 items-center rounded-control border bg-surface transition-[border-color,box-shadow] duration-fast focus-within:border-indigo focus-within:shadow-focus max-md:h-11"
        :class="[error ? 'border-danger' : 'border-line-strong', disabled || readonly ? 'bg-surface-sunken' : '']"
      >
        <span v-if="prefix || $slots.prefix" class="flex shrink-0 items-center ps-2.5 text-body text-muted select-none"><slot name="prefix">{{ prefix }}</slot></span>
        <input
          :id="id"
          ref="input"
          v-model="model"
          :type="inputType"
          :autocomplete="autocomplete"
          :dir="dir"
          :required="required"
          :disabled="disabled"
          :readonly="readonly"
          :inputmode="inputmode"
          :placeholder="placeholder"
          :min="min"
          :max="max"
          :step="step"
          :maxlength="maxlength"
          :aria-invalid="invalid"
          :aria-describedby="ids"
          class="h-full w-full min-w-0 rounded-control bg-transparent px-2.5 text-body outline-none placeholder:text-muted read-only:text-muted disabled:cursor-not-allowed max-md:text-base"
          :class="[type === 'password' ? 'pe-9 max-md:pe-11' : '', dir === 'ltr' && !adorned ? 'rtl:text-right' : '', type === 'number' ? 'tabular-nums' : '']"
        >
        <span v-if="suffix || $slots.suffix" class="flex shrink-0 items-center pe-2.5 text-body text-muted select-none"><slot name="suffix">{{ suffix }}</slot></span>
        <button
          v-if="type === 'password'"
          type="button"
          class="absolute inset-y-0 end-0 grid w-9 place-items-center rounded-control text-muted hover:text-ink max-md:w-11"
          :aria-label="reveal ? t('ui.hidePassword') : t('ui.showPassword')"
          :aria-pressed="reveal"
          @click="reveal = !reveal"
        >
          <UiIcon :name="reveal ? 'eyeOff' : 'eye'" :size="16" />
        </button>
      </div>
    </template>
  </UiField>
</template>
