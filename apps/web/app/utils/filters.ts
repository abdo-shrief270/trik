import type { Ref, WritableComputedRef } from 'vue'

/**
 * Binds a single-choice filter (a stage, a status, a queue) to UiFilterChips, whose model may also be a list:
 * `<UiFilterChips v-model="chip" … />` with `const chip = chipModel(stage)`. Anything but one id is ignored.
 */
export function chipModel<T extends string>(model: Ref<T>): WritableComputedRef<string | string[] | undefined> {
  return computed({
    get: () => model.value as string,
    set: (v) => {
      if (typeof v === 'string' && v !== model.value) model.value = v as T
    },
  })
}
