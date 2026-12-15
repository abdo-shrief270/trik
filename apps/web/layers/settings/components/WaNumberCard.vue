<script setup lang="ts">
import { providerName } from '../utils/whatsapp'
import {
  accountKey,
  accountTone,
  alertTone,
  dismissAlert,
  healthLevel,
  nameKey,
  nameTone,
  numberColor,
  numberName,
  numberPhone,
  qualityKey,
  qualityTone,
  readDismissed,
  tierUsage,
  visibleAlerts,
  type NumberAlert,
  type NumberHealth,
  type WaNumber,
} from '../utils/whatsappSetup'

/**
 * One WhatsApp number (#267) with its health (#54): the label, colour and default team, whether messages arrive,
 * and what WhatsApp reports about it: quality (green, yellow, red: the success, warning and danger tokens, never
 * lime), the messaging limit and today's use of it, the sending speed, the display name and the account, with the
 * alerts of the last days. The health is read again when `tick` changes (a live alert, the slow poll).
 */
const props = defineProps<{ number: WaNumber; canManage: boolean; teamName?: string | null; tick?: number }>()
const emit = defineEmits<{ edit: []; disconnect: []; test: [] }>()
const { t, te, locale } = useI18n()
const toast = useToast()
const session = useSessionStore()

const active = computed(() => props.number.status === 'active')
const test = computed(() => !!props.number.test)
const health = ref<NumberHealth | null>(null)
const failed = ref(false)
const refreshing = ref(false)

async function load() {
  if (!props.number.id || !active.value || test.value) return
  try {
    health.value = (await call(useApi().GET('/whatsapp/numbers/{number}/health', { params: { ...inWorkspace(), path: { number: props.number.id } } }))).data ?? null
    failed.value = false
  } catch {
    failed.value = !health.value
  }
}
onMounted(load)
watch(() => props.tick, load)

async function refresh() {
  if (!props.number.id || refreshing.value) return
  refreshing.value = true
  try {
    health.value = (await call(useApi().POST('/whatsapp/numbers/{number}/health', { params: { ...inWorkspace(), path: { number: props.number.id } } }))).data ?? null
    failed.value = false
    toast.success(t('whatsapp.health.refreshed'))
  } catch (e) {
    toast.error(t(e instanceof ApiError && e.status === 429 ? 'whatsapp.health.refreshWait' : e instanceof ApiError ? problemMessageKey(e.problem) : 'errors.generic'))
  } finally {
    refreshing.value = false
  }
}

/** What the list already knows, until the full health arrives. */
const summary = computed(() => health.value ?? props.number.health ?? null)
const usage = computed(() => tierUsage(health.value ?? { messaging_tier: props.number.health?.messaging_tier }))
const level = computed(() => healthLevel(summary.value, usage.value))
const flags = computed(() => summary.value?.policy_flags ?? [])
const speed = computed(() => health.value?.messages_per_second ?? ((summary.value?.throughput_level ?? '').toUpperCase() === 'HIGH' ? 1000 : 80))
const checked = computed(() => (summary.value?.checked_at ? relativeTime(summary.value.checked_at, locale.value) : ''))
const flagLabel = (flag: string) => (te(`whatsapp.health.flags.${flag}`) ? t(`whatsapp.health.flags.${flag}`) : flag.replaceAll('_', ' ').toLowerCase())

// Alerts: dismissed ones are remembered in this browser.
const store = () => (import.meta.client ? window.localStorage : null)
const dismissed = ref<string[]>([])
onMounted(() => (dismissed.value = readDismissed(store(), session.workspaceId ?? '')))
const alerts = computed(() => visibleAlerts(health.value?.alerts, dismissed.value))
const dismiss = (a: NumberAlert) => (dismissed.value = dismissAlert(store(), session.workspaceId ?? '', a.id))
function alertText(a: NumberAlert): string {
  const d = (a.data ?? {}) as Record<string, unknown>
  const n = (v: unknown) => formatNumber(typeof v === 'number' ? v : 0, locale.value)
  const q = (v: unknown) => t(`whatsapp.health.quality.${qualityKey(typeof v === 'string' ? v : '')}`)
  return t(`whatsapp.health.alerts.${a.kind}.body`, { used: n(d.used), limit: n(d.limit), from: q(d.from), to: q(d.to), name: typeof d.verified_name === 'string' ? d.verified_name : props.number.verified_name ?? '' })
}

const DOT = { success: 'bg-success', warning: 'bg-warning', danger: 'bg-danger', neutral: 'bg-muted' } as const
const TEXT = { success: 'text-success', warning: 'text-warning', danger: 'text-danger', neutral: 'text-muted' } as const
const BAR = { ok: 'bg-indigo', near: 'bg-warning', full: 'bg-danger', none: 'bg-muted' } as const
const title = computed(() => numberName(props.number))
</script>

<template>
  <article class="rounded-card border border-line bg-surface" :aria-label="title" :data-number="number.id" :data-health="active && !test ? level : undefined">
    <header class="flex flex-wrap items-start gap-x-3 gap-y-2 px-5 pt-4 sm:px-6">
      <span class="mt-1.5 size-3 shrink-0 rounded-chip" :style="{ backgroundColor: numberColor(number.color) }" aria-hidden="true" />
      <div class="min-w-0 flex-1 basis-52">
        <h3 class="flex flex-wrap items-center gap-2 font-bold">
          <bdi class="truncate" :dir="number.label ? 'auto' : 'ltr'">{{ title }}</bdi>
          <UiBadge v-if="test" tone="info" data-test-badge>{{ t('whatsapp.list.test') }}</UiBadge>
          <UiBadge :tone="active ? 'success' : 'neutral'">{{ t(`whatsapp.status.${active ? 'active' : 'disconnected'}`) }}</UiBadge>
        </h3>
        <p class="mt-0.5 text-caption text-muted">
          <span v-if="number.label" dir="ltr">{{ numberPhone(number) }}</span>
          <template v-if="number.label && (number.verified_name || !test)"> · </template>
          <bdi v-if="number.verified_name">{{ number.verified_name }}</bdi>
          <template v-if="!test"><template v-if="number.verified_name"> · </template>{{ providerName(number.provider ?? '') }}</template>
        </p>
        <p v-if="active" class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-caption">
          <span class="inline-flex items-center gap-1 text-muted"><UiIcon name="building" :size="14" />{{ teamName ? t('whatsapp.list.team', { name: teamName }) : t('whatsapp.list.noTeam') }}</span>
          <span v-if="test" class="text-muted">{{ t('whatsapp.list.testNote') }}</span>
          <span v-else-if="number.webhook_verified_at" class="inline-flex items-center gap-1 font-semibold text-success" data-webhook="verified"><UiIcon name="check" :size="14" />{{ t('whatsapp.testMessage.verified') }}</span>
          <span v-else class="inline-flex items-center gap-1 font-semibold text-warning" data-webhook="unverified"><UiIcon name="alert" :size="14" />{{ t('whatsapp.list.unverified') }}</span>
        </p>
      </div>
      <div v-if="canManage && active" class="flex flex-wrap items-center gap-1">
        <UiButton v-if="!test && !number.webhook_verified_at" variant="secondary" size="sm" data-test-message @click="emit('test')">{{ t('whatsapp.testMessage.send') }}</UiButton>
        <UiButton variant="ghost" size="sm" :aria-label="t('whatsapp.list.editOne', { name: title })" data-edit-number @click="emit('edit')">{{ t('whatsapp.list.edit') }}</UiButton>
        <UiButton variant="ghost" size="sm" :aria-label="t('whatsapp.list.disconnectOne', { name: title })" @click="emit('disconnect')">{{ t('whatsapp.disconnect') }}</UiButton>
      </div>
    </header>

    <!-- health: real, connected numbers only -->
    <section v-if="active && !test" class="mt-4 border-t border-line px-5 py-4 sm:px-6" :aria-label="t('whatsapp.health.title')">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h4 class="flex items-center gap-1 text-sm font-bold">
          {{ t('whatsapp.health.title') }}
          <UiHelp :title="t('whatsapp.health.title')" :text="t('whatsapp.health.help')" :href="helpUrl('number-health', locale)" />
        </h4>
        <p class="flex items-center gap-2 text-caption text-muted">
          <span v-if="checked">{{ t('whatsapp.health.checked', { when: checked }) }}</span>
          <UiButton v-if="canManage" icon="refresh" variant="ghost" size="sm" :loading="refreshing" :label="t('whatsapp.health.refresh')" @click="refresh" />
        </p>
      </div>

      <p v-if="failed" class="mt-2 text-body text-muted">{{ t('whatsapp.health.failed') }}</p>
      <UiAlert v-else-if="health?.error" class="mt-2" tone="warning">{{ t('whatsapp.health.stale') }}</UiAlert>

      <ul v-if="alerts.length" class="mt-3 space-y-2" data-alerts>
        <li v-for="a in alerts" :key="a.id">
          <UiAlert :tone="alertTone(a.kind)" :title="t(`whatsapp.health.alerts.${a.kind}.title`)" dismissible @dismiss="dismiss(a)">
            {{ alertText(a) }}
            <span v-if="a.created_at" class="block text-caption opacity-80">{{ relativeTime(a.created_at, locale) }}</span>
          </UiAlert>
        </li>
      </ul>

      <dl class="mt-3 grid gap-x-6 gap-y-4 sm:grid-cols-2">
        <div>
          <dt class="text-caption text-muted">{{ t('whatsapp.health.qualityLabel') }}</dt>
          <dd class="mt-0.5 flex items-center gap-2 font-semibold" :class="TEXT[qualityTone(summary?.quality_rating)]" :data-quality="qualityKey(summary?.quality_rating)">
            <span class="size-2.5 rounded-chip" :class="DOT[qualityTone(summary?.quality_rating)]" aria-hidden="true" />
            {{ t(`whatsapp.health.quality.${qualityKey(summary?.quality_rating)}`) }}
          </dd>
          <dd class="text-caption text-muted">{{ t(`whatsapp.health.qualityHint.${qualityKey(summary?.quality_rating)}`) }}</dd>
        </div>
        <div>
          <dt class="text-caption text-muted">{{ t('whatsapp.health.limitLabel') }}</dt>
          <dd class="mt-0.5 font-semibold">
            <template v-if="usage.limit === null">{{ t('whatsapp.health.limitNone') }}</template>
            <template v-else-if="typeof usage.limit === 'number'">{{ t('whatsapp.health.limitValue', { n: formatNumber(usage.limit, locale) }) }}</template>
            <span v-else class="text-muted">{{ t('whatsapp.health.unknown') }}</span>
          </dd>
          <dd class="text-caption text-muted">{{ t('whatsapp.health.limitHint') }}</dd>
        </div>
        <div class="sm:col-span-2">
          <dt class="flex flex-wrap items-baseline justify-between gap-2 text-caption text-muted">
            <span>{{ t('whatsapp.health.usedLabel') }}</span>
            <span v-if="typeof usage.limit === 'number'" class="font-semibold" :class="usage.level === 'full' ? 'text-danger' : usage.level === 'near' ? 'text-warning' : 'text-ink'">
              {{ t('whatsapp.health.usedOf', { used: formatNumber(usage.used, locale), limit: formatNumber(usage.limit, locale) }) }}
              <template v-if="usage.share !== null"> · <span dir="ltr">{{ formatPercent(Math.min(usage.share, 9.99), locale, 0) }}</span></template>
            </span>
            <span v-else class="font-semibold text-ink">{{ t('whatsapp.health.usedOnly', { used: formatNumber(usage.used, locale) }) }}</span>
          </dt>
          <dd v-if="typeof usage.limit === 'number'" class="mt-1.5">
            <div class="h-2 overflow-hidden rounded-chip bg-ink/[.08]" role="img" :aria-label="t('whatsapp.health.usedOf', { used: formatNumber(usage.used, locale), limit: formatNumber(usage.limit, locale) })">
              <div class="h-full rounded-chip" :class="BAR[usage.level]" :style="{ width: `${Math.round(Math.min(usage.share ?? 0, 1) * 100)}%` }" />
            </div>
            <p v-if="usage.level !== 'ok'" class="mt-1 text-caption" :class="usage.level === 'full' ? 'text-danger' : 'text-warning'">{{ t(`whatsapp.health.usage.${usage.level}`) }}</p>
          </dd>
        </div>
        <div>
          <dt class="text-caption text-muted">{{ t('whatsapp.health.speedLabel') }}</dt>
          <dd class="mt-0.5 font-semibold">{{ t('whatsapp.health.speedValue', { n: formatNumber(speed, locale) }) }}</dd>
        </div>
        <div>
          <dt class="text-caption text-muted">{{ t('whatsapp.health.nameLabel') }}</dt>
          <dd class="mt-0.5 flex items-center gap-2 font-semibold" :class="TEXT[nameTone(summary?.name_status)]">
            <span class="size-2.5 rounded-chip" :class="DOT[nameTone(summary?.name_status)]" aria-hidden="true" />
            {{ t(`whatsapp.health.name.${nameKey(summary?.name_status)}`) }}
          </dd>
          <dd v-if="number.verified_name" class="text-caption text-muted"><bdi>{{ number.verified_name }}</bdi></dd>
        </div>
        <div class="sm:col-span-2">
          <dt class="text-caption text-muted">{{ t('whatsapp.health.accountLabel') }}</dt>
          <dd class="mt-0.5 flex items-center gap-2 font-semibold" :class="TEXT[accountTone(summary?.account_status)]" :data-account="accountKey(summary?.account_status)">
            <span class="size-2.5 rounded-chip" :class="DOT[accountTone(summary?.account_status)]" aria-hidden="true" />
            {{ t(`whatsapp.health.account.${accountKey(summary?.account_status)}`) }}
          </dd>
          <dd v-if="flags.length" class="mt-1.5 flex flex-wrap gap-1.5">
            <span v-for="f in flags" :key="f" class="rounded-md bg-danger-bg px-1.5 py-0.5 text-caption font-semibold text-danger">{{ flagLabel(f) }}</span>
          </dd>
        </div>
      </dl>
    </section>
    <div v-else class="pb-4" />
  </article>
</template>
