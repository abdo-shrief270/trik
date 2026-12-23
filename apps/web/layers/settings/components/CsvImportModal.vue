<script setup lang="ts">
import type { components } from '~/types/api'

/** A CSV sent once and read at once (S22: product costs, ad spend): the file, then what was saved and which lines were not. */
type Result = components['schemas']['CsvImportResult']
const open = defineModel<boolean>({ required: true })
const props = defineProps<{ title: string; hint: string; send: (file: File, key: string) => Promise<Result> }>()
const emit = defineEmits<{ done: [Result] }>()
const { t, te, locale } = useI18n()
const file = ref<File | null>(null)
const result = ref<Result | null>(null)
const problem = ref('')
const { busy, run, message } = useSettingsAction()
// a page may hold two of these (product costs and ad spend), both in the document: "Import" must send its own form
const form = useId()
let key = crypto.randomUUID()
watch(open, (v) => { if (v) { file.value = null; result.value = null; problem.value = ''; key = crypto.randomUUID() } })
watch(file, () => { key = crypto.randomUUID() })
async function submit() {
  problem.value = file.value ? '' : t('shippingPage.paid.noFile')
  if (!file.value) return
  await run('import', async () => {
    result.value = await props.send(file.value!, key)
    emit('done', result.value)
  }, undefined, (e) => { problem.value = e instanceof ApiError && e.status === 422 ? t('csvImport.unreadable') : message(e); return true })
}
</script>

<template>
  <UiModal v-model="open" :title="title">
    <div v-if="result" class="flex flex-col gap-3">
      <UiAlert :tone="result.rejected ? 'warning' : 'success'">{{ t('csvImport.saved', { n: formatNumber(result.saved, locale), all: formatNumber(result.rows, locale) }, result.rows) }}</UiAlert>
      <template v-if="result.errors.length">
        <p class="font-medium">{{ t('csvImport.rejected', { n: formatNumber(result.rejected, locale) }, result.rejected) }}</p>
        <ul class="max-h-64 divide-y divide-line-soft overflow-y-auto rounded-control border border-line text-caption"><li v-for="(e, i) in result.errors" :key="i" class="flex justify-between gap-3 px-3 py-1.5"><span>{{ t('csvImport.line', { n: e.line }) }}<template v-if="e.column"> · <bdi>{{ e.column }}</bdi></template></span><span class="text-danger">{{ te(`csvImport.reasons.${e.reason}`) ? t(`csvImport.reasons.${e.reason}`) : t('csvImport.reasons.invalid') }}</span></li></ul>
      </template>
    </div>
    <form v-else :id="form" class="flex flex-col gap-3" novalidate @submit.prevent="submit">
      <UiAlert v-if="problem" tone="danger" live="assertive">{{ problem }}</UiAlert>
      <slot />
      <label class="flex flex-col gap-1.5 text-caption font-medium">{{ t('shippingPage.paid.file') }}<input type="file" accept=".csv,text/csv" class="text-body font-normal file:me-3 file:rounded-control file:border file:border-line-strong file:bg-surface file:px-3 file:py-1.5" @change="file = ($event.target as HTMLInputElement).files?.[0] ?? null"></label>
      <p class="text-caption text-muted">{{ hint }}</p>
    </form>
    <template #footer>
      <UiButton v-if="result" @click="open = false">{{ t('settingsUi.done') }}</UiButton>
      <template v-else><UiButton variant="secondary" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" :form="form" :loading="busy === 'import'">{{ t('shippingPage.paid.import') }}</UiButton></template>
    </template>
  </UiModal>
</template>
