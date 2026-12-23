<script setup lang="ts">
import type { components } from '~/types/api'
import type { Deal } from '../utils/deals'

/** Why a deal was lost, asked when it goes to a lost stage: a reason from the workspace's list, and a note. */
const props = defineProps<{ deal: Deal | null; reasons: components['schemas']['LostReason'][]; loading: boolean; failure: string }>()
const emit = defineEmits<{ submit: [reason: string | null, note: string | null] }>()
const open = defineModel<boolean>({ default: false })
const { t } = useI18n()
const reason = ref('')
const note = ref('')
const attempted = ref(false)
const id = useId()
watch(open, (v) => { if (v) { reason.value = ''; note.value = ''; attempted.value = false } })
const error = computed(() => (attempted.value && props.reasons.length && !reason.value ? t('crm.lost.required') : undefined))
function submit() {
  attempted.value = true
  if (error.value || props.loading) return
  emit('submit', reason.value || null, note.value.trim() || null)
}
</script>

<template>
  <UiModal v-model="open" size="sm" :title="t('crm.lost.title')" :dismissible="!loading">
    <form :id="id" class="space-y-4" novalidate @submit.prevent="submit">
      <p class="text-muted"><bdi>{{ deal?.title }}</bdi></p>
      <UiSelect v-if="reasons.length" v-model="reason" required :label="t('crm.lost.reason')" :placeholder="t('crm.segments.choose')" :error="error" :options="reasons.map((r) => ({ value: r.id, label: r.label }))" />
      <UiTextarea v-model="note" :label="t('crm.lost.note')" :maxlength="500" :rows="3" dir="auto" />
      <UiAlert v-if="failure" tone="danger" live="assertive">{{ failure }}</UiAlert>
    </form>
    <template #footer>
      <UiButton variant="ghost" :disabled="loading" @click="open = false">{{ t('ui.cancel') }}</UiButton>
      <UiButton type="submit" :form="id" :loading="loading">{{ t('crm.lost.save') }}</UiButton>
    </template>
  </UiModal>
</template>
