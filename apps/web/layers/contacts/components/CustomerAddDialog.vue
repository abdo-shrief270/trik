<script setup lang="ts">
import { idempotencyKeeper } from '../../inbox/utils/templates'
import { toWesternDigits } from '../../ui/utils/format'

/** "Add customer" (W10): a phone number, and what is known about them. A number that is already a customer opens theirs. */
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()
const keys = idempotencyKeeper()
const form = reactive({ phone: '', name: '', email: '', language: '' })
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
const existing = ref<string | null>(null)
const id = useId()
watch(open, (v) => {
  if (!v) return
  Object.assign(form, { phone: '', name: '', email: '', language: '' })
  attempted.value = false
  failure.value = ''
  existing.value = null
})
watch(() => form.phone, () => { existing.value = null })
const digits = computed(() => toWesternDigits(form.phone).replace(/[^\d+]/g, ''))
const errors = computed(() => (attempted.value ? {
  phone: !form.phone.trim() ? t('forms.required') : digits.value.replace(/\D/g, '').length < 8 ? t('customers.add.phoneInvalid') : undefined,
  name: [...form.name.trim()].length > 255 ? t('forms.tooLong') : undefined,
  email: form.email.trim() && checkEmail(form.email) ? t('forms.email') : undefined,
} : {}))
async function save() {
  attempted.value = true
  failure.value = ''
  await nextTick()
  if (saving.value) return
  if (Object.values(errors.value).some(Boolean)) return void focusFirstInvalid(document.getElementById(id) ?? document)
  const body = { phone: digits.value, name: form.name.trim() || null, email: form.email.trim().toLowerCase() || null, language: form.language || null }
  saving.value = true
  try {
    const made = (await call(useApi().POST('/contacts', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor(body) } }, body }))).data
    keys.reset()
    open.value = false
    toast.success(t('customers.add.done'))
    await navigateTo(`/contacts/${made.id}`)
  } catch (e) {
    if (e instanceof ApiError && e.code === 'contact-exists') {
      const found = e.problem.extra?.contact_id
      existing.value = typeof found === 'string' ? found : null
      failure.value = t('customers.add.exists')
    } else if (e instanceof ApiError && e.status === 422) failure.value = t(e.field('phone') ? 'customers.add.phoneInvalid' : 'customers.profile.invalid')
    else failure.value = t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" :title="t('customers.add.title')" size="sm" :dismissible="!saving">
    <form :id="id" class="space-y-4" novalidate @submit.prevent="save">
      <UiInput v-model="form.phone" type="tel" inputmode="tel" required :label="t('contacts.col.phone')" :hint="t('customers.add.phoneHint')" :error="errors.phone" dir="ltr" autocomplete="off" maxlength="32" />
      <UiInput v-model="form.name" :label="t('contacts.col.name')" :error="errors.name" dir="auto" autocomplete="off" maxlength="255" />
      <UiInput v-model="form.email" type="email" inputmode="email" :label="t('customers.col.email')" :error="errors.email" dir="ltr" autocomplete="off" />
      <UiSelect v-model="form.language" :label="t('customers.profile.language')" :hint="t('customers.profile.languageHint')" :options="[{ value: '', label: t('customers.profile.languageNone') }, { value: 'ar', label: t('customers.profile.languages.ar') }, { value: 'en', label: t('customers.profile.languages.en') }]" />
      <UiAlert v-if="failure" :tone="existing ? 'warning' : 'danger'" live="assertive">
        {{ failure }}
        <template v-if="existing" #action><UiButton size="sm" variant="secondary" :to="`/contacts/${existing}`">{{ t('customers.panel.profile') }}</UiButton></template>
      </UiAlert>
    </form>
    <template #footer>
      <UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="id" :loading="saving">{{ t('customers.add.save') }}</UiButton>
    </template>
  </UiModal>
</template>
