<script setup lang="ts">
import type { AuditDetail } from '../utils/audit'

/** The small line under an audit row: a role change, the invited email, or how many orders a bulk action reached. */
defineProps<{ detail: AuditDetail | null }>()
const { t, te, locale } = useI18n()
const role = (id: string) => (te(`roles.${id}`) ? t(`roles.${id}`) : id)
</script>

<template>
  <span v-if="detail" class="block text-caption font-normal text-muted">
    <template v-if="detail.kind === 'roles'">{{ t('audit.roleChange', { from: role(detail.from), to: role(detail.to) }) }}</template>
    <bdi v-else-if="detail.kind === 'email'" dir="ltr" class="break-all">{{ detail.email }}</bdi>
    <template v-else>{{ t('audit.bulk', { done: formatNumber(detail.done, locale), total: formatNumber(detail.total, locale) }, detail.total) }}</template>
  </span>
</template>
