<script setup lang="ts">
import type { components } from '~/types/api'
import { CURRENCIES } from '../../settings/utils/workspace'

/** Import ad spend from a CSV (W27, #222): the file, its platform and currency when the file does not say (a file in dollars read as pounds would make every ad
 * look fifty times cheaper), then what was saved and which lines were not. */
type Result = components['schemas']['CsvImportResult']
const open = defineModel<boolean>({ required: true })
const emit = defineEmits<{ imported: [] }>()
const { t, num, count, currency: shopCurrency } = useReportText()
const file = ref<File | null>(null)
const platform = ref('')
const currency = ref('')
const currencies = computed(() => [...new Set([shopCurrency.value, ...CURRENCIES])].map((c) => ({ value: c as string, label: c as string })))
const error = ref('')
const result = ref<Result | null>(null)
const input = ref<HTMLInputElement | null>(null)
watch(open, (on) => { if (on) { file.value = null; error.value = ''; result.value = null; platform.value = ''; currency.value = shopCurrency.value } })
const platforms = computed(() => [{ value: '', label: t('reports.ads.import.fromFile') }, ...(['meta', 'tiktok', 'google', 'snapchat', 'other'] as const).map((p) => ({ value: p as string, label: t(`reports.ads.platform.${p}`) }))])
function pick(e: Event) {
  file.value = (e.target as HTMLInputElement).files?.[0] ?? null
  error.value = file.value && file.value.size > 4 * 1024 * 1024 ? t('reports.ads.import.tooLarge') : ''
}
const attempt = useAttempt((key: string, print: { name: string; size: number; at: number; platform: string; currency: string }) => {
  const body = new FormData()
  body.append('file', file.value!)
  if (print.platform) body.append('platform', print.platform)
  if (print.currency) body.append('currency', print.currency)
  return call(useApi().POST('/profit/ad-spend/import', { params: { header: { ...inWorkspace().header, 'Idempotency-Key': key } }, body: body as never, bodySerializer: (b) => b as never }))
})
const busy = attempt.busy
async function send() {
  if (!file.value) return void (error.value = t('reports.ads.import.pick'))
  if (error.value) return
  try {
    const res = await attempt.run({ name: file.value.name, size: file.value.size, at: file.value.lastModified, platform: platform.value, currency: currency.value })
    if (!res) return
    result.value = res.data
    if (res.data.saved) emit('imported')
  } catch (e) {
    error.value = e instanceof ApiError ? t(e.code === 'csv-too-large' ? 'reports.ads.import.tooLarge' : e.problem.errors?.file ? 'reports.ads.import.unreadable' : problemMessageKey(e.problem)) : t('errors.generic')
  }
}
</script>

<template>
  <UiModal v-model="open" :title="t('reports.ads.import.title')" :dismissible="!busy">
    <div v-if="result" class="space-y-3">
      <UiAlert :tone="result.rejected ? 'warning' : 'success'" live="polite">{{ t('reports.ads.import.done', { saved: num(result.saved), rows: count('rows', result.rows) }) }}</UiAlert>
      <template v-if="result.errors.length">
        <p class="font-semibold">{{ t('reports.ads.import.rejected', { n: num(result.rejected) }) }}</p>
        <ul class="max-h-56 divide-y divide-line-soft overflow-y-auto rounded-card border border-line px-3"><li v-for="(e, i) in result.errors" :key="i" class="py-1.5 text-caption"><b class="font-semibold">{{ t('reports.ads.import.line', { n: num(e.line) }) }}</b><bdi v-if="e.column" class="text-muted"> · {{ e.column }}</bdi> · {{ t(`reports.ads.import.reason.${e.reason}`) }}</li></ul>
      </template>
    </div>
    <form v-else id="ad-spend" class="space-y-3.5" novalidate @submit.prevent="send">
      <p class="text-muted">{{ t('reports.ads.import.intro') }}</p>
      <UiField v-slot="{ id, describedBy, invalid }" :label="t('reports.ads.import.file')" :error="error || undefined">
        <input :id="id" ref="input" type="file" accept=".csv,.txt,text/csv,text/plain" class="sr-only" :aria-describedby="describedBy" :aria-invalid="invalid" @change="pick">
        <div class="flex items-center gap-3 rounded-control border border-dashed border-line-strong px-3 py-3"><UiButton size="sm" variant="secondary" tabindex="-1" @click="input?.click()"><UiIcon name="upload" :size="14" />{{ t('reports.ads.import.choose') }}</UiButton><span class="min-w-0 truncate text-caption text-muted"><bdi>{{ file?.name ?? t('reports.ads.import.none') }}</bdi></span></div>
      </UiField>
      <UiSelect v-model="platform" :label="t('reports.ads.form.platform')" :options="platforms" />
      <UiSelect v-model="currency" :label="t('reports.ads.form.currency')" :hint="t('reports.ads.import.currencyHint')" :options="currencies" />
      <p class="text-caption text-muted">{{ t('reports.ads.import.wins') }}</p>
    </form>
    <template #footer>
      <UiButton v-if="result" @click="open = false">{{ t('ui.close') }}</UiButton>
      <template v-else><UiButton variant="ghost" :disabled="busy" @click="open = false">{{ t('ui.cancel') }}</UiButton><UiButton type="submit" form="ad-spend" :loading="busy">{{ t('reports.ads.import.send') }}</UiButton></template>
    </template>
  </UiModal>
</template>
