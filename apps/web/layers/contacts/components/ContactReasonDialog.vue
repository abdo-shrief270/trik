<script setup lang="ts">
/**
 * "Block this customer" and "Flag this customer": one dialog with a reason (optional for a block, required for a
 * flag, 500 characters). The parent runs the request and closes the dialog when it worked.
 */
const props = defineProps<{ mode: 'block' | 'flag'; name: string; loading?: boolean }>()
const emit = defineEmits<{ submit: [reason: string] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const reason = ref('')
const attempted = ref(false)
watch(open, (v) => {
  if (v) {
    reason.value = ''
    attempted.value = false
  }
})
const error = computed(() => (attempted.value && props.mode === 'flag' && !reason.value.trim() ? t('customers.flag.reasonRequired') : undefined))
function submit() {
  attempted.value = true
  if (error.value || props.loading) return
  emit('submit', reason.value)
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t(`customers.${mode}.title`, { name })" :dismissible="!loading">
    <form :id="`contact-${mode}-form`" class="space-y-4" novalidate @submit.prevent="submit">
      <p class="text-body text-muted">{{ t(`customers.${mode}.body`) }}</p>
      <UiTextarea v-model="reason" :label="t(`customers.${mode}.reason`)" :hint="t(`customers.${mode}.reasonHint`)" :error="error" :maxlength="500" :rows="3" dir="auto" :required="mode === 'flag'" />
    </form>
    <template #footer>
      <UiButton variant="ghost" :disabled="loading" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="`contact-${mode}-form`" :variant="mode === 'block' ? 'danger' : 'primary'" :loading="loading">{{ t(`customers.${mode}.confirm`) }}</UiButton>
    </template>
  </UiModal>
</template>
