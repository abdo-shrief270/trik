<script setup lang="ts">
/**
 * One control action (#423, #424): says what will happen, asks for a reason (always), and what the action needs on
 * top: a typed name for the drastic ones, a new email, or the runbook's two identity checks. A stale code makes
 * adminCall ask for a fresh one and retry, so the action itself never handles step-up.
 */
export interface ActionField {
  confirmText?: string
  email?: boolean
  identityChecks?: boolean
  /** the action takes no reason (approving someone else's request: theirs is on record) */
  noReason?: boolean
}

export interface ActionInput { reason: string; email?: string; identity_checks?: { email_code: boolean; whatsapp_code: boolean } }

const props = defineProps<{ title: string; description: string; danger?: boolean; fields?: ActionField; run: (input: ActionInput) => Promise<void> }>()
const emit = defineEmits<{ close: []; done: [] }>()
const open = ref(true)
watch(open, (v) => { if (!v) emit('close') })

const { t } = useI18n()
const reason = ref('')
const confirm = ref('')
const email = ref('')
const emailCode = ref(false)
const whatsappCode = ref(false)
const busy = ref(false)
const error = ref<string | null>(null)

const ready = computed(() =>
  (props.fields?.noReason || reason.value.trim().length >= 3)
  && (!props.fields?.confirmText || confirm.value.trim() === props.fields.confirmText)
  && (!props.fields?.email || /.+@.+\..+/.test(email.value))
  && (!props.fields?.identityChecks || (emailCode.value && whatsappCode.value)),
)

async function submit() {
  if (!ready.value) return
  busy.value = true
  error.value = null
  try {
    await props.run({
      reason: reason.value.trim(),
      ...(props.fields?.email ? { email: email.value.trim() } : {}),
      ...(props.fields?.identityChecks ? { identity_checks: { email_code: emailCode.value, whatsapp_code: whatsappCode.value } } : {}),
    })
    emit('done')
  } catch (e) {
    error.value = e instanceof ApiError ? (Object.values(e.problem.errors ?? {})[0]?.[0] ?? e.problem.detail ?? t('errors.generic')) : t('errors.generic')
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" :title="title">
    <form class="flex flex-col gap-3" @submit.prevent="submit">
      <p class="text-[15px] text-muted">{{ description }}</p>
      <UiInput v-if="fields?.email" v-model="email" :label="t('actions.newEmail')" type="email" dir="ltr" />
      <fieldset v-if="fields?.identityChecks" class="rounded-xl bg-paper p-3 text-sm">
        <legend class="font-semibold">{{ t('actions.identity') }}</legend>
        <label class="mt-1 flex gap-2"><input v-model="emailCode" type="checkbox"> {{ t('actions.emailCode') }}</label>
        <label class="mt-1 flex gap-2"><input v-model="whatsappCode" type="checkbox"> {{ t('actions.whatsappCode') }}</label>
      </fieldset>
      <UiInput v-if="!fields?.noReason" v-model="reason" :label="t('actions.reason')" :hint="t('actions.reasonHint')" />
      <UiInput v-if="fields?.confirmText" v-model="confirm" :label="t('actions.typeName', { name: fields.confirmText })" />
      <p v-if="error" role="alert" class="text-sm text-danger">{{ error }}</p>
      <div class="flex justify-end gap-2">
        <UiButton variant="ghost" @click="emit('close')">{{ t('workspace.cancel') }}</UiButton>
        <UiButton type="submit" :variant="danger ? 'danger' : 'primary'" :loading="busy" :disabled="!ready">{{ title }}</UiButton>
      </div>
    </form>
  </UiModal>
</template>
