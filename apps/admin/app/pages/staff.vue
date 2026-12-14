<script setup lang="ts">
const { t, locale } = useI18n()
useHead({ title: () => `${t('nav.staff')} · Trik admin` })

interface Member { email?: string; name?: string; role?: string; granted_at?: string; granted_by?: string; note?: string | null }
const { data: staff, status, error, refresh } = useAsyncData('admin-staff', async () =>
  ((await adminCall(() => useAdminApi().GET('/admin/staff'))).data ?? []) as Member[],
)
const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('states.staff.name'), primary: true },
  { id: 'email', label: t('states.staff.email') },
  { id: 'role', label: t('states.staff.role') },
  { id: 'granted_at', label: t('states.staff.granted'), class: 'text-muted' },
])
</script>

<template>
  <UiPage>
    <UiPageHeader :title="t('nav.staff')" :subtitle="t('staff.sub')">
      <code class="inline-block max-w-full rounded-control bg-surface-sunken px-3 py-2 font-mono text-sm break-words" dir="ltr">php artisan trik:staff grant|revoke|list</code>
    </UiPageHeader>

    <UiTable :caption="t('nav.staff')" :columns="columns" :rows="staff ?? []" row-key="email" stack :loading="status === 'pending'" :error="!!error" :skeleton-rows="3">
      <template #cell-name="{ row }">
        <span dir="auto">{{ row.name }}</span>
        <span v-if="row.note" class="block text-caption font-normal text-muted" dir="auto">{{ row.note }}</span>
      </template>
      <template #cell-email="{ row }"><bdi class="break-all" dir="ltr">{{ row.email }}</bdi></template>
      <template #cell-role="{ row }"><UiBadge :tone="row.role === 'owner' ? 'danger' : 'neutral'">{{ row.role ? t(`roles.${row.role}`) : '–' }}</UiBadge></template>
      <template #cell-granted_at="{ row }">
        <template v-if="row.granted_at">{{ formatDate(row.granted_at, locale, 'medium') }}<template v-if="row.granted_by"> · <bdi dir="auto">{{ row.granted_by }}</bdi></template></template>
        <template v-else>–</template>
      </template>
      <template #empty><UiEmptyState icon="eye" :title="t('states.empty.staffTitle')" :body="t('states.empty.staffBody')" /></template>
      <template #error><UiErrorState :message="t('states.error.list')" :retrying="status === 'pending'" @retry="refresh()" /></template>
    </UiTable>
  </UiPage>
</template>
