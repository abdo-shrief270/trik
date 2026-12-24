<script setup lang="ts">
/**
 * The rules a new password must meet, ticked off as the seller types (the API's rule: `passwordRules()`).
 * Give it an `id` and pass the same id to the input's `describedby`, so a screen reader reads the rules with the
 * field. Not a live region: the list changes on every key press.
 *
 *   <UiInput v-model="password" type="password" :describedby="rulesId" … />
 *   <PasswordRules :id="rulesId" :value="password" />
 *
 * Ticks are green (success on a light surface), never lime.
 */
const props = defineProps<{ id: string; value: string }>()
const { t } = useI18n()
const met = computed(() => passwordRules(props.value))
</script>

<template>
  <ul :id="id" class="flex flex-wrap gap-x-4 gap-y-1 text-caption" :aria-label="t('auth.rules.title')">
    <li v-for="rule in PASSWORD_RULES" :key="rule" class="flex items-center gap-1.5" :class="met[rule] ? 'text-success' : 'text-muted'">
      <UiIcon v-if="met[rule]" name="check" :size="13" />
      <span v-else class="mx-1 size-[5px] rounded-pill bg-line-strong" aria-hidden="true" />
      <span>{{ t(`auth.rules.${rule}`) }}<span class="sr-only">: {{ met[rule] ? t('auth.rules.met') : t('auth.rules.unmet') }}</span></span>
    </li>
  </ul>
</template>
