<script setup lang="ts">
import type { components } from '~/types/api'

type Diagnostics = components['schemas']['AdminDiagnostics']

const props = defineProps<{ workspaceId: string }>()
const { t, locale } = useI18n()
const data = ref<Diagnostics | null>(null)
const failed = ref(false)

async function load() {
  failed.value = false
  try {
    data.value = (await adminCall(() => useAdminApi().GET('/admin/workspaces/{workspace}/diagnostics', { params: { path: { workspace: props.workspaceId } } }))).data
  } catch {
    failed.value = true
  }
}
onMounted(load)
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
const tone = (status: string) => (status === 'failed' ? 'danger' : status === 'read' || status === 'delivered' ? 'success' : 'neutral')
</script>

<template>
  <div class="flex flex-col gap-4">
    <UiCard v-if="failed"><UiErrorState compact :message="t('states.error.diagnostics')" @retry="load" /></UiCard>
    <HqDetailSkeleton v-else-if="!data" />
    <template v-else>
      <section v-for="n in data.numbers" :key="n.id" class="rounded-card border border-line bg-surface p-5">
        <h2 class="text-title font-bold"><span dir="ltr">{{ n.display_phone_number ?? n.id }}</span> <span class="block text-sm font-normal text-muted sm:inline">{{ n.provider }} · {{ t('diagnostics.lastWebhook', { when: ago(n.last_webhook_at) }) }}</span></h2>
        <p v-if="!n.sends.length" class="mt-2 text-sm text-muted">{{ t('diagnostics.noSends') }}</p>
        <div v-else class="overflow-x-auto"><table class="mt-3 w-full min-w-[32rem] text-sm">
          <thead class="text-muted"><tr><th class="py-1 text-start">{{ t('diagnostics.when') }}</th><th class="text-start">{{ t('diagnostics.to') }}</th><th class="text-start">{{ t('diagnostics.what') }}</th><th class="text-start">{{ t('workspace.status') }}</th><th class="text-start">{{ t('diagnostics.code') }}</th></tr></thead>
          <tbody class="divide-y divide-line">
            <tr v-for="(s, i) in n.sends" :key="i">
              <td class="py-1.5 text-muted">{{ ago(s.at) }}</td>
              <td class="font-mono text-xs"><span dir="ltr">{{ s.recipient }}</span></td>
              <td>{{ s.template ? `${s.type} · ${s.template}` : s.type }}</td>
              <td><UiBadge :tone="tone(s.status)">{{ s.status }}</UiBadge></td>
              <td class="font-mono text-xs"><span dir="ltr">{{ s.error_code ?? '' }}<span v-if="(s.attempts ?? 0) > 1" class="text-muted"> ×{{ s.attempts }}</span></span></td>
            </tr>
          </tbody>
        </table></div>
      </section>

      <section v-for="s in data.stores" :key="s.id" class="rounded-card border border-line bg-surface p-5">
        <h2 class="text-title font-bold"><span dir="ltr">{{ s.shop_domain }}</span> <span class="block text-sm font-normal text-muted sm:inline">{{ s.platform }} · {{ t('diagnostics.lastWebhook', { when: ago(s.last_webhook_at) }) }}</span></h2>
        <p v-if="!s.problems.length" class="mt-2 text-sm text-success">{{ t('diagnostics.noProblems') }}</p>
        <ul v-else class="mt-3 divide-y divide-line text-sm">
          <li v-for="(p, i) in s.problems" :key="i" class="py-2">
            <span class="text-muted">{{ ago(p.at) }}</span> · <span class="font-mono text-xs" dir="ltr">{{ p.topic }}</span>
            <UiBadge class="ms-1" :tone="p.stuck ? 'warning' : 'danger'">{{ p.stuck ? t('diagnostics.stuck') : (p.outcome ?? t('diagnostics.error')) }}</UiBadge>
            <span class="ms-1 text-xs text-muted">{{ t('diagnostics.attempts', { n: p.attempts }) }}</span>
            <p v-if="p.error" class="mt-1 font-mono text-xs text-danger" dir="ltr">{{ p.error }}</p>
          </li>
        </ul>
      </section>

      <section class="rounded-card border border-line bg-surface p-5">
        <h2 class="text-title font-bold">{{ t('diagnostics.confirmations') }}</h2>
        <ul class="mt-2 flex flex-wrap gap-1.5 text-xs"><li v-for="(c, k) in data.confirmations_30d" :key="k"><UiBadge>{{ k }} · {{ c }}</UiBadge></li></ul>
        <p v-if="!data.confirmation_problems.length" class="mt-3 text-sm text-success">{{ t('diagnostics.noConfirmationProblems') }}</p>
        <div v-else class="overflow-x-auto"><table class="mt-3 w-full min-w-[32rem] text-sm">
          <tbody class="divide-y divide-line">
            <tr v-for="(r, i) in data.confirmation_problems" :key="i">
              <td class="py-1.5 text-muted">{{ ago(r.at) }}</td>
              <td><UiBadge :tone="r.status === 'failed' ? 'danger' : 'warning'">{{ r.status }}</UiBadge></td>
              <td class="font-mono text-xs"><span dir="ltr">{{ r.outcome }}</span></td>
              <td class="text-xs text-muted">{{ t('diagnostics.runCounts', { m: r.messages_sent, r: r.reminders_sent }) }}</td>
            </tr>
          </tbody>
        </table></div>
      </section>
      <p class="text-xs text-muted">{{ t('diagnostics.privacy') }}</p>
    </template>
  </div>
</template>
