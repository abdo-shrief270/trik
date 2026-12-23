<script setup lang="ts">
import type { FlagsCell, MergeRow, OrdersCell } from '../utils/merge'

/**
 * One value of the merge comparison (W63): the keeper's, the other customer's, or what stays after the merge.
 * Phones and emails are shown as the API sent them (masked for a role without `contacts.pii.view`).
 */
const props = defineProps<{ row: MergeRow; column: 'keeper' | 'other' | 'after' }>()
const { t, locale } = useI18n()
const { timeZone } = useWorkspaceSettings()
const value = computed(() => props.row[props.column])
const kind = computed(() => (props.row.id.startsWith('attr:') ? 'attr' : props.row.id))
const num = (n: number) => formatNumber(n, locale.value)

const text = computed(() => {
  const v = value.value
  if (v === null || v === undefined || v === '') return ''
  switch (kind.value) {
    case 'language':
      return v === 'ar' || v === 'en' ? t(`customers.profile.languages.${v}`) : String(v)
    case 'since':
      return formatDate(String(v), locale.value, 'medium', timeZone.value)
    case 'attr': {
      const type = props.row.attribute?.type
      if (type === 'date') return formatDate(String(v), locale.value, 'medium') || String(v)
      if (type === 'number' && typeof v === 'number') return formatNumber(v, locale.value, { maximumFractionDigits: 6 })
      return String(v)
    }
    case 'orders': {
      const o = v as OrdersCell
      return o.open ? `${num(o.orders)} · ${t('customers.value.openN', { n: num(o.open) })}` : num(o.orders)
    }
    case 'conversations':
      return props.column === 'after' ? (v ? t('customerSafety.merge.oneConversation') : '') : v ? num(v as number) : ''
    case 'flags':
      return (v as FlagsCell).codes.map((c) => t(`customers.flags.code.${c}`)).join(t('customers.listJoin'))
    default:
      return String(v)
  }
})
const consent = computed(() => (kind.value === 'marketing' || kind.value === 'utility' ? (value.value as 'granted' | 'revoked' | 'none') : null))
</script>

<template>
  <UiChip v-if="consent" :tone="consent === 'granted' ? 'ok' : consent === 'revoked' ? 'bad' : 'mute'">{{ t(`consent.status.${consent}`) }}</UiChip>
  <UiChip v-else-if="kind === 'blocked'" :tone="value ? 'bad' : 'mute'">{{ value ? t('customers.blocked.badge') : t('customerSafety.merge.notBlocked') }}</UiChip>
  <span v-else-if="!text" class="font-normal text-muted">{{ t(kind === 'flags' || kind === 'conversations' ? 'customerSafety.merge.none' : 'customerSafety.merge.empty') }}</span>
  <bdi v-else-if="kind === 'phone'" dir="ltr" class="whitespace-nowrap">{{ formatPhone(String(value)) }}</bdi>
  <bdi v-else-if="kind === 'email'" class="break-all">{{ text }}</bdi>
  <bdi v-else class="break-words">{{ text }}</bdi>
</template>
