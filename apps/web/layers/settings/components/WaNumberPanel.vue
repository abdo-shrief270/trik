<script setup lang="ts">
import { canUseOwnApp } from '../utils/ownMetaApp'
import { providerName } from '../utils/whatsapp'
import {
  accountKey,
  accountTone,
  nameKey,
  nameTone,
  numberName,
  numberPhone,
  qualityKey,
  qualityTone,
  tierUsage,
  type NumberHealth,
  type WaNumber,
} from '../utils/whatsappSetup'

/**
 * S8's end panel: one WhatsApp number (#267) with what WhatsApp reports about it (#54): quality (green, yellow, red:
 * the success, warning and danger tokens, never lime), the messaging limit and today's use of it, the sending speed,
 * the display name and the account; then its settings in Trik, a test message and disconnecting. The page reads the
 * health (`health`, `refresh`), so the table and the panel always agree.
 */
const props = defineProps<{ number: WaNumber; canManage: boolean; ownApp?: boolean; health: NumberHealth | null; failed: boolean; refreshing: boolean }>()
const emit = defineEmits<{ close: []; disconnect: []; test: []; refresh: []; saved: []; dirty: [boolean]; ownApp: [] }>()
const { t, te, locale } = useI18n()

const active = computed(() => props.number.status === 'active')
const test = computed(() => !!props.number.test)

/** What the list already knows, until the full health arrives. */
const summary = computed(() => props.health ?? props.number.health ?? null)
const usage = computed(() => tierUsage(props.health ?? { messaging_tier: props.number.health?.messaging_tier }))
const flags = computed(() => summary.value?.policy_flags ?? [])
const speed = computed(() => props.health?.messages_per_second ?? ((summary.value?.throughput_level ?? '').toUpperCase() === 'HIGH' ? 1000 : 80))
const checked = computed(() => (summary.value?.checked_at ? relativeTime(summary.value.checked_at, locale.value) : ''))
const flagLabel = (flag: string) => (te(`whatsapp.health.flags.${flag}`) ? t(`whatsapp.health.flags.${flag}`) : flag.replaceAll('_', ' ').toLowerCase())

const DOT = { success: 'bg-success', warning: 'bg-warning', danger: 'bg-danger', neutral: 'bg-muted' } as const
const TEXT = { success: 'text-success', warning: 'text-warning', danger: 'text-danger', neutral: 'text-muted' } as const
const BAR = { ok: undefined, near: 'warning', full: 'danger', none: undefined } as const
const title = computed(() => numberName(props.number))
</script>

<template>
  <UiEndPanel :title="title" @close="emit('close')">
    <template #subtitle>
      <span v-if="number.label" dir="ltr">{{ numberPhone(number) }}</span><template v-if="number.verified_name"><template v-if="number.label"> · </template><bdi>{{ number.verified_name }}</bdi></template><template v-if="!test"> · {{ providerName(number.provider ?? '') }}</template>
    </template>
    <p v-if="test" class="text-caption text-muted">{{ t('whatsapp.list.testNote') }}</p>
    <SettingsCard v-else-if="active" :title="t('whatsapp.health.title')" :level="3" padded>
      <template #actions>
        <UiHelp :title="t('whatsapp.health.title')" :text="t('whatsapp.health.help')" :href="helpUrl('number-health', locale)" />
        <UiButton v-if="canManage" icon="refresh" variant="ghost" size="sm" :loading="refreshing" :label="t('whatsapp.health.refresh')" @click="emit('refresh')" />
      </template>
      <p v-if="checked" class="text-caption text-muted">{{ t('whatsapp.health.checked', { when: checked }) }}</p>
      <p v-if="failed" class="text-caption text-muted">{{ t('whatsapp.health.failed') }}</p>
      <UiAlert v-else-if="health?.error" class="mt-2" tone="warning">{{ t('whatsapp.health.stale') }}</UiAlert>
      <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-3">
        <div>
          <dt class="text-caption text-muted">{{ t('whatsapp.health.qualityLabel') }}</dt>
          <dd class="mt-0.5 flex items-center gap-2 font-semibold" :class="TEXT[qualityTone(summary?.quality_rating)]" :data-quality="qualityKey(summary?.quality_rating)">
            <span class="size-2 shrink-0 rounded-pill" :class="DOT[qualityTone(summary?.quality_rating)]" aria-hidden="true" />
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
        <div class="col-span-2">
          <dt class="flex flex-wrap items-baseline justify-between gap-2 text-caption text-muted">
            <span>{{ t('whatsapp.health.usedLabel') }}</span>
            <span v-if="typeof usage.limit === 'number'" class="font-semibold" :class="usage.level === 'full' ? 'text-danger' : usage.level === 'near' ? 'text-warning' : 'text-ink'">
              {{ t('whatsapp.health.usedOf', { used: formatNumber(usage.used, locale), limit: formatNumber(usage.limit, locale) }) }}
              <template v-if="usage.share !== null"> · <span dir="ltr">{{ formatPercent(Math.min(usage.share, 9.99), locale, 0) }}</span></template>
            </span>
            <span v-else class="font-semibold text-ink">{{ t('whatsapp.health.usedOnly', { used: formatNumber(usage.used, locale) }, usage.used) }}</span>
          </dt>
          <dd v-if="typeof usage.limit === 'number'" class="mt-1.5">
            <UiProgress :value="Math.round(Math.min(usage.share ?? 0, 1) * 100)" :tone="BAR[usage.level]" :label="t('whatsapp.health.usedOf', { used: formatNumber(usage.used, locale), limit: formatNumber(usage.limit, locale) })" />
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
            <span class="size-2 shrink-0 rounded-pill" :class="DOT[nameTone(summary?.name_status)]" aria-hidden="true" />
            {{ t(`whatsapp.health.name.${nameKey(summary?.name_status)}`) }}
          </dd>
          <dd v-if="number.verified_name" class="text-caption text-muted"><bdi>{{ number.verified_name }}</bdi></dd>
        </div>
        <div class="col-span-2">
          <dt class="text-caption text-muted">{{ t('whatsapp.health.accountLabel') }}</dt>
          <dd class="mt-0.5 flex items-center gap-2 font-semibold" :class="TEXT[accountTone(summary?.account_status)]" :data-account="accountKey(summary?.account_status)">
            <span class="size-2 shrink-0 rounded-pill" :class="DOT[accountTone(summary?.account_status)]" aria-hidden="true" />
            {{ t(`whatsapp.health.account.${accountKey(summary?.account_status)}`) }}
          </dd>
          <dd v-if="flags.length" class="mt-1.5 flex flex-wrap gap-1.5">
            <span v-for="f in flags" :key="f" class="rounded-chip bg-danger-bg px-1.5 text-caption font-medium text-danger">{{ flagLabel(f) }}</span>
          </dd>
        </div>
      </dl>
    </SettingsCard>
    <SettingsCard v-if="active && !test && (number.own_app || (ownApp && canUseOwnApp(number)))" :title="t('whatsapp.ownApp.card')" :level="3" padded data-own-app-card>
      <template v-if="number.own_app" #actions><UiChip :tone="number.own_app.state === 'receiving' ? 'ok' : 'warn'">{{ t(`whatsapp.ownApp.chip.${number.own_app.state}`) }}</UiChip></template>
      <p class="text-caption text-muted">
        <template v-if="number.own_app">{{ t('whatsapp.ownApp.appId') }} <bdi dir="ltr">{{ number.own_app.app_id }}</bdi></template>
        <template v-else>{{ t(number.needs_own_app ? 'whatsapp.ownApp.missing.body' : 'whatsapp.ownApp.cardMove') }}</template>
      </p>
      <UiButton v-if="ownApp" class="mt-3" size="sm" variant="secondary" data-own-app-open @click="emit('ownApp')">{{ t(number.own_app ? 'whatsapp.ownApp.manage' : number.needs_own_app ? 'whatsapp.ownApp.missing.action' : 'whatsapp.ownApp.open') }}</UiButton>
    </SettingsCard>
    <WaNumberForm v-if="canManage && active" :number="number" @saved="emit('saved')" @dirty="emit('dirty', $event)" />
    <template v-if="canManage && active" #footer>
      <UiButton v-if="!test" size="sm" variant="secondary" data-test-message @click="emit('test')">{{ t('whatsapp.testMessage.send') }}</UiButton>
      <UiButton size="sm" class="ms-auto" variant="danger-quiet" @click="emit('disconnect')">{{ t('whatsapp.disconnect') }}</UiButton>
    </template>
  </UiEndPanel>
</template>
