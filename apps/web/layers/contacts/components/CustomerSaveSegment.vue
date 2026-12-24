<script setup lang="ts">
import { idempotencyKeeper } from '../../inbox/utils/templates'
import type { CustomersQuery } from '../utils/customers'

/** "Save as segment" (W10): the list's filters become a segment that keeps itself up to date. */
const props = defineProps<{ filters: Omit<CustomersQuery, 'q' | 'phone'>; labels: string[]; searching: boolean }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const toast = useToast()
const { reload } = useCustomerSegments()
const keys = idempotencyKeeper()
const name = ref('')
const attempted = ref(false)
const saving = ref(false)
const failure = ref('')
const id = useId()
watch(open, (v) => {
  if (!v) return
  name.value = [...props.labels.join(t('customers.listJoin'))].slice(0, 80).join('')
  attempted.value = false
  failure.value = ''
})
const error = computed(() => (!attempted.value ? undefined : !name.value.trim() ? t('forms.required') : [...name.value.trim()].length > 80 ? t('forms.tooLong') : undefined))
async function save() {
  attempted.value = true
  if (error.value || saving.value) return
  saving.value = true
  failure.value = ''
  const body = { name: name.value.trim(), filters: props.filters }
  try {
    const made = (await call(useApi().POST('/crm/segments', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': keys.keyFor(body) } }, body }))).data
    keys.reset()
    void reload()
    open.value = false
    toast.success(t('crm.segments.saved'), { action: { label: t('customers.saveSegment.open'), onClick: () => void navigateTo({ path: '/contacts/segments', query: { s: made.id } }) } })
  } catch (e) {
    failure.value = e instanceof ApiError && (e.code === 'segment-name-taken' || e.code === 'segment-limit') ? t(`crm.segments.errors.${e.code}`) : t(e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <UiModal v-model="open" :title="t('customers.saveSegment.title')" size="sm" :dismissible="!saving">
    <form :id="id" class="space-y-4" novalidate @submit.prevent="save">
      <p class="text-muted">{{ t('customers.saveSegment.body') }}</p>
      <p class="flex flex-wrap gap-1.5"><UiChip v-for="l in labels" :key="l" tone="info">{{ l }}</UiChip></p>
      <p v-if="searching" class="text-caption text-muted">{{ t('customers.saveSegment.search') }}</p>
      <UiInput v-model="name" :label="t('crm.segments.name')" :error="error" required dir="auto" autocomplete="off" maxlength="80" />
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template #footer>
      <UiButton variant="ghost" :disabled="saving" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="id" :loading="saving">{{ t('crm.segments.save') }}</UiButton>
    </template>
  </UiModal>
</template>
