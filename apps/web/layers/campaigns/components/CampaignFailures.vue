<script setup lang="ts">
import type { operations } from '~/types/api'
import { FAILURE_CAUSES, failureFix } from '../utils/campaigns'

/**
 * Why messages of a campaign failed, by cause, biggest first (GET /campaigns/{campaign}/failures), each with what can be
 * done. Asked again when the failed count changes; a failure to load leaves the count above as it is.
 */
type Row = operations['campaignFailures']['responses'][200]['content']['application/json']['data'][number]
const props = defineProps<{ campaign: string; failed: number }>()
const { t, locale } = useI18n()
const { can } = usePermissions()
const rows = ref<Row[] | null>(null)
const broken = ref(false)
async function load() {
  const id = props.campaign
  try {
    const data = (await call(useApi().GET('/campaigns/{campaign}/failures', { params: { ...inWorkspace(), path: { campaign: id } } }))).data
    if (id !== props.campaign) return
    // a cause this build has no words for reads "other"
    rows.value = data.map((r) => ((FAILURE_CAUSES as readonly string[]).includes(r.cause) ? r : { ...r, cause: 'other' }))
    broken.value = false
  } catch {
    broken.value = rows.value === null
  }
}
watch(() => [props.campaign, props.failed], ([id], before) => {
  if (before && before[0] !== id) rows.value = null
  void load()
}, { immediate: true })
const num = (n: number) => formatNumber(n, locale.value)
const link = (cause: string) => { const f = failureFix(cause); return f && (!f.permission || can(f.permission)) ? f.to : null }
</script>

<template>
  <section class="overflow-hidden rounded-card border border-line bg-surface" aria-labelledby="campaign-failures">
    <header class="flex flex-wrap items-baseline gap-x-2.5 px-4 py-3">
      <h2 id="campaign-failures" class="text-title font-semibold">{{ t('campaigns.failures.title') }}</h2>
      <!-- only once the causes are known: Meta may charge for the ones that may have arrived -->
      <p v-if="rows && !rows.some((r) => r.cause === 'may_have_arrived')" class="text-caption text-muted">{{ t('campaigns.failures.free') }}</p>
    </header>
    <UiErrorState v-if="broken" compact class="px-4 pb-4" :message="t('campaigns.failures.error')" @retry="load" />
    <UiSkeletonRows v-else-if="!rows" class="px-4 pb-4" shape="lines" :rows="2" />
    <template v-else>
      <table class="w-full text-start max-md:hidden">
        <thead class="border-y border-line bg-surface-page text-caption text-muted">
          <tr>
            <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('campaigns.failures.why') }}</th>
            <th scope="col" class="px-3 py-2 text-end font-medium">{{ t('campaigns.stat.audience') }}</th>
            <th scope="col" class="px-4 py-2 text-start font-medium">{{ t('campaigns.failures.todo') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in rows" :key="r.cause" class="border-b border-line-soft last:border-b-0">
            <th scope="row" class="px-4 py-2.5 text-start font-normal">{{ t(`campaigns.failures.cause.${r.cause}`) }}</th>
            <td class="px-3 py-2.5 text-end">{{ num(r.count) }}</td>
            <td class="px-4 py-2.5 text-muted">
              <NuxtLink v-if="link(r.cause)" :to="link(r.cause)!" class="text-indigo hover:underline">{{ t(`campaigns.failures.fix.${r.cause}`) }}</NuxtLink>
              <template v-else>{{ t(`campaigns.failures.fix.${r.cause}`) }}</template>
            </td>
          </tr>
        </tbody>
      </table>
      <ul class="px-4 pb-2 md:hidden">
        <li v-for="r in rows" :key="r.cause" class="flex items-start justify-between gap-4 border-t border-line-soft py-2.5">
          <span class="min-w-0">
            <span class="block">{{ t(`campaigns.failures.cause.${r.cause}`) }}</span>
            <NuxtLink v-if="link(r.cause)" :to="link(r.cause)!" class="text-caption text-indigo">{{ t(`campaigns.failures.fix.${r.cause}`) }}</NuxtLink>
            <span v-else class="block text-caption text-muted">{{ t(`campaigns.failures.fix.${r.cause}`) }}</span>
          </span>
          <strong class="font-semibold">{{ num(r.count) }}</strong>
        </li>
      </ul>
    </template>
  </section>
</template>
