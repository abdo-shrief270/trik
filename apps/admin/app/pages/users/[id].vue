<script setup lang="ts">
import type { components } from '~/types/api'

type User = components['schemas']['AdminUser']

const { t, locale } = useI18n()
const route = useRoute()
const session = useAdminSession()
const user = ref<User | null>(null)
const failed = ref(false)
useHead({ title: () => `${user.value?.name ?? t('nav.users')} · Trik admin` })

onMounted(async () => {
  try {
    user.value = (await adminCall(() => useAdminApi().GET('/admin/users/{user}', { params: { path: { user: String(route.params.id) } } }))).data
  } catch {
    failed.value = true
  }
})
const ago = (iso?: string | null) => (iso ? relativeTime(iso, locale.value) : '–')
</script>

<template>
  <div class="mx-auto max-w-5xl px-8 py-10">
    <NuxtLink to="/users" class="text-sm text-indigo-strong hover:underline">← {{ t('nav.users') }}</NuxtLink>
    <p v-if="failed" role="alert" class="mt-6 text-danger">{{ t('errors.generic') }}</p>
    <UiSpinner v-if="!user && !failed" class="mt-8" />

    <template v-if="user">
      <div class="mt-3 flex flex-wrap items-center gap-3">
        <h1 class="font-display text-3xl font-bold">{{ user.name }}</h1>
        <UiBadge v-if="user.staff_role" tone="danger">{{ t('users.staff', { role: t(`roles.${user.staff_role}`) }) }}</UiBadge>
      </div>
      <p class="mt-1 text-sm text-muted" dir="ltr">{{ user.email }} · {{ user.id }}</p>

      <dl class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.email') }}</dt><dd class="mt-1 font-medium">{{ user.email_verified_at ? t('users.verifiedAt', { when: ago(user.email_verified_at) }) : t('users.unverified') }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.twoFactor') }}</dt><dd class="mt-1 font-medium">{{ user.two_factor ? t('workspace.on') : t('workspace.off') }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.signIn') }}</dt><dd class="mt-1 font-medium" :class="user.sign_in.locked ? 'text-danger' : ''">{{ user.sign_in.locked ? t('users.locked') : t('users.failedAttempts', { n: user.sign_in.failed_attempts }) }}</dd></div>
        <div class="rounded-2xl border border-line bg-white p-4"><dt class="text-xs text-muted">{{ t('users.joined') }}</dt><dd class="mt-1 font-medium">{{ ago(user.created_at) }}</dd></div>
      </dl>

      <div class="mt-4 grid gap-4 lg:grid-cols-2">
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('nav.workspaces') }}</h2>
          <ul class="mt-3 divide-y divide-line text-sm">
            <li v-for="w in user.workspaces" :key="w.id" class="flex items-center gap-2 py-2">
              <NuxtLink v-if="session.can('platform.workspaces.view')" :to="`/workspaces/${w.id}`" class="font-medium text-indigo-strong hover:underline">{{ w.name }}</NuxtLink>
              <span v-else>{{ w.name }}</span>
              <UiBadge>{{ w.role }}</UiBadge><UiBadge v-if="w.lab" tone="warning">LAB</UiBadge>
            </li>
          </ul>
          <p v-for="o in user.organizations" :key="o.id" class="mt-2 text-xs text-muted">{{ t('users.organization', { name: o.name, role: o.role }) }}</p>
        </section>
        <section class="rounded-2xl border border-line bg-white p-5">
          <h2 class="font-display text-lg font-bold">{{ t('users.sessions') }}</h2>
          <ul class="mt-3 divide-y divide-line text-sm">
            <li v-for="(s, i) in user.sessions" :key="i" class="flex justify-between py-2"><span>{{ s.device }} <span class="font-mono text-xs text-muted" dir="ltr">{{ s.network }}</span></span><span class="text-muted">{{ ago(s.last_active_at) }}</span></li>
            <li v-for="(tk, i) in user.tokens" :key="`t${i}`" class="flex justify-between py-2"><span>{{ tk.name }} <UiBadge v-if="tk.admin" tone="danger">admin</UiBadge></span><span class="text-muted">{{ t('users.lastUsed', { when: ago(tk.last_used_at) }) }}</span></li>
            <li v-if="!user.sessions.length && !user.tokens.length" class="py-2 text-muted">{{ t('users.noSessions') }}</li>
          </ul>
          <p class="mt-2 text-xs text-muted">{{ t('users.privacy') }}</p>
        </section>
      </div>
    </template>
  </div>
</template>
