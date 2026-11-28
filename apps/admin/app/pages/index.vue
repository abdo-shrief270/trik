<script setup lang="ts">
const { t } = useI18n()
const session = useAdminSession()
useHead({ title: () => `${t('nav.overview')} · Trik admin` })
</script>

<template>
  <div class="mx-auto max-w-4xl px-8 py-10">
    <h1 class="font-display text-3xl font-bold">{{ t('overview.hello', { name: session.staff.value?.name ?? '' }) }}</h1>
    <p class="mt-2 text-muted">{{ t('overview.sub') }}</p>

    <section class="mt-8 rounded-2xl border border-line bg-white p-6" aria-labelledby="access">
      <h2 id="access" class="text-lg font-bold">{{ t('overview.yourAccess') }}</h2>
      <p class="mt-1 text-[15px] text-muted">{{ t('overview.role', { role: session.staff.value?.role ? t(`roles.${session.staff.value.role}`) : '' }) }}</p>
      <ul class="mt-4 flex flex-wrap gap-2">
        <li v-for="p in session.staff.value?.permissions ?? []" :key="p"><UiBadge>{{ p }}</UiBadge></li>
      </ul>
    </section>

    <section class="mt-6 rounded-2xl border border-dashed border-line p-6 text-[15px] text-muted">
      {{ t('overview.soon') }}
    </section>
  </div>
</template>
