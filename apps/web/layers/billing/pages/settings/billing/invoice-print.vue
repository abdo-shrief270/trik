<script setup lang="ts">
/**
 * The printable invoice (#371) in its own tab. The API serves it as a self-contained HTML page behind the session
 * and the workspace (or organisation) header, so a plain link cannot open it: it is fetched here and shown in a
 * sandboxed frame that cannot run scripts, whatever the page holds. "Print" prints the frame alone.
 */
definePageMeta({ layout: false })
const { t } = useI18n()
const route = useRoute()
const session = useSessionStore()
useHead({ title: () => `${t('billing.print.title')} · ${t('brand.name')}` })

const html = ref<string | null>(null)
const failed = ref<ApiError | null>(null)
const frame = ref<HTMLIFrameElement | null>(null)
async function load() {
  failed.value = null
  const invoice = typeof route.query.invoice === 'string' ? route.query.invoice : ''
  const org = typeof route.query.org === 'string' ? route.query.org : ''
  try {
    if (!invoice) throw new ApiError({ status: 404, code: 'not-found' })
    const res = org
      ? await billingFile(`/organization/billing/invoices/${encodeURIComponent(invoice)}/html`, 'text/html', { 'X-Organization-Id': org })
      : await billingFile(`/billing/invoices/${encodeURIComponent(invoice)}/html`, 'text/html')
    html.value = await res.text()
  } catch (e) {
    failed.value = e instanceof ApiError ? e : new ApiError(toProblem(0, null))
  }
}
watch(() => session.workspaceId, (id) => { if (id) void load() }, { immediate: true })
const print = () => frame.value?.contentWindow?.print()
</script>

<template>
  <main class="flex min-h-dvh flex-col bg-surface-page">
    <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-surface px-gutter py-3">
      <h1 class="font-display text-title font-bold">{{ t('billing.print.title') }}</h1>
      <div class="flex flex-wrap gap-2">
        <UiButton variant="ghost" size="sm" to="/settings/billing">{{ t('billing.print.back') }}</UiButton>
        <UiButton size="sm" :disabled="!html" @click="print">{{ t('billing.print.print') }}</UiButton>
      </div>
    </header>
    <div class="flex flex-1 flex-col px-gutter py-4">
      <UiErrorState v-if="failed" :message="t(failed.status === 404 ? 'billing.invoice.notFound' : problemMessageKey(failed.problem))" :no-retry="failed.status === 404 || failed.status === 403" @retry="load" />
      <UiSkeleton v-else-if="html === null" class="h-96 w-full !rounded-card" />
      <!-- no allow-scripts: the invoice cannot run code here. allow-same-origin only lets this page call print() on it. -->
      <iframe v-else ref="frame" :srcdoc="html" sandbox="allow-same-origin allow-modals" :title="t('billing.print.title')" class="min-h-96 w-full flex-1 rounded-card border border-line bg-white" />
    </div>
  </main>
</template>
