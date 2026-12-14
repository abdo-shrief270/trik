<script setup lang="ts">
import type { RoleChoice } from '../utils/team'

/**
 * Pick one role: each with its name, one line on what it is for, and a "?" that lists what it can do (#83). Only
 * the roles the chooser may give are passed in (`roleChoices()`); the API checks again.
 *
 *   <RolePicker v-model="invite.choice" :label="t('team.role')" :choices="choices" />
 */
defineProps<{ label: string; choices: RoleChoice[] }>()
const model = defineModel<string>({ required: true })
const id = useId()
</script>

<template>
  <fieldset>
    <legend class="mb-1.5 text-sm font-semibold">{{ label }}</legend>
    <ul class="flex flex-col gap-2">
      <li
        v-for="(c, i) in choices"
        :key="c.value"
        class="flex items-start gap-3 rounded-control border px-3 py-2.5 transition-colors duration-fast"
        :class="model === c.value ? 'border-indigo bg-indigo-soft' : 'border-line-strong bg-surface'"
      >
        <input :id="`${id}-${i}`" v-model="model" type="radio" :name="id" :value="c.value" :aria-describedby="c.description ? `${id}-${i}-d` : undefined" class="mt-1 size-4 shrink-0 accent-indigo" >
        <label :for="`${id}-${i}`" class="min-w-0 flex-1 cursor-pointer">
          <span class="block font-semibold">{{ c.label }}</span>
          <span v-if="c.description" :id="`${id}-${i}-d`" class="block text-sm text-muted">{{ c.description }}</span>
        </label>
        <RoleHelp :role="c" />
      </li>
    </ul>
  </fieldset>
</template>
