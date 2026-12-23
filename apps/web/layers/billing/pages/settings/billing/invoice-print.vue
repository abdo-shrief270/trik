<script setup lang="ts">
/**
 * The printable invoice (#371, A13) in its own tab. The API serves it as a self-contained HTML page behind the session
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
  <main class="flex min-h-dvh flex-col bg-surface-sunken">
    <header class="flex min-h-topbar items-center gap-x-3 gap-y-2 border-b border-line bg-surface px-gutter py-2">
      <UiButton variant="ghost" size="sm" to="/settings/billing" class="-ms-2"><UiIcon name="arrowStart" :size="14" /><span class="max-sm:sr-only">{{ t('billing.print.back') }}</span></UiButton>
      <h1 class="min-w-0 truncate text-title font-semibold">{{ t('billing.print.title') }}</h1>
      <UiButton size="sm" class="ms-auto max-sm:hidden" :disabled="!html" @click="print"><UiIcon name="print" :size="14" />{{ t('billing.print.print') }}</UiButton>
    </header>
    <div class="flex flex-1 flex-col px-3 py-4 sm:px-gutter sm:py-8">
      <UiErrorState v-if="failed" :message="t(failed.status === 404 ? 'billing.invoice.notFound' : problemMessageKey(failed.problem))" :no-retry="failed.status === 404 || failed.status === 403" @retry="load" />
      <div v-else-if="html === null" role="status" class="mx-auto w-full max-w-[790px]"><span class="sr-only">{{ t('billing.print.loading') }}</span><UiSkeleton class="h-96 w-full !rounded-chip" /></div>
      <!-- no allow-scripts: the invoice cannot run code here. allow-same-origin only lets this page call print() on it.
           data-theme="light": a paper is white in both themes, on screen and printed. -->
      <iframe v-else ref="frame" data-theme="light" :srcdoc="html" sandbox="allow-same-origin allow-modals" :title="t('billing.print.title')" class="mx-auto min-h-[70dvh] w-full max-w-[790px] flex-1 rounded-chip border border-line bg-surface shadow-2 [color-scheme:light]" />
    </div>
    <UiBottomBar :label="t('billing.print.title')" class="sm:hidden"><UiButton size="lg" block :disabled="!html" @click="print"><UiIcon name="print" :size="16" />{{ t('billing.print.print') }}</UiButton></UiBottomBar>
  </main>
</template>
