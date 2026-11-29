<script setup lang="ts">
const { t } = useI18n()
useHead({ title: () => `${t('nav.staff')} · Trik admin` })

interface Member { email?: string; name?: string; role?: string; granted_at?: string; granted_by?: string; note?: string | null }
const { data: staff, status } = useAsyncData('admin-staff', async () =>
  ((await adminCall(() => useAdminApi().GET('/admin/staff'))).data ?? []) as Member[],
)
</script>

<template>
  <div class="mx-auto max-w-4xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('nav.staff') }}</h1>
    <p class="mt-2 text-muted">{{ t('staff.sub') }}</p>
    <p class="mt-2 font-mono text-sm text-muted" dir="ltr">php artisan trik:staff grant|revoke|list</p>

    <div v-if="status === 'pending'" class="mt-6 space-y-3"><UiSkeleton v-for="n in 3" :key="n" class="h-12" /></div>
    <ul v-else class="mt-6 divide-y divide-line rounded-2xl border border-line bg-white">
      <li v-for="m in staff ?? []" :key="m.email" class="flex flex-wrap items-center gap-3 px-6 py-4">
        <div class="min-w-0 flex-1">
          <p class="font-semibold">{{ m.name }}</p>
          <p class="text-sm text-muted" dir="ltr">{{ m.email }}</p>
          <p v-if="m.note" class="text-sm text-muted">{{ m.note }}</p>
        </div>
        <UiBadge :tone="m.role === 'owner' ? 'danger' : 'neutral'">{{ m.role ? t(`roles.${m.role}`) : '' }}</UiBadge>
      </li>
    </ul>
  </div>
</template>
