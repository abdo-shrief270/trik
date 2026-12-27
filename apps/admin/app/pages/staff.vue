<script setup lang="ts">

/** Staff and roles (H18): who may open HQ, and what each role may do, read from the API's own role map (it can't drift). */
type Roles = { roles: string[]; permissions: { key: string; description: string; roles: Record<string, boolean> }[] }

const { t, te } = useI18n()
const session = useAdminSession()
const { when, day, num } = useWhen()
useHead({ title: () => `${t('nav.staff')} · Trik HQ` })

const { data: staff, status, error, refresh } = useAsyncData('admin-staff', async () => (await adminCall(() => useAdminApi().GET('/admin/staff'))).data)
// not refresh(): Nuxt empties the list when that gets no answer
useLive('staff', async () => { staff.value = (await adminCall(() => useAdminApi().GET('/admin/staff'))).data })
const { data: roles, status: rolesStatus, error: rolesError, refresh: refreshRoles } = useAsyncData('admin-staff-roles', async () => (await adminCall(() => useAdminApi().GET('/admin/staff/roles'))).data as Roles)
const columns = computed<HqColumn[]>(() => [
  { id: 'name', label: t('states.staff.name'), primary: true },
  { id: 'email', label: t('states.staff.email') },
  { id: 'role', label: t('states.staff.role') },
  { id: 'two_factor', label: t('users.security') },
  { id: 'granted_at', label: t('states.staff.granted'), class: 'text-muted' },
  { id: 'last_active_at', label: t('users.lastActive'), class: 'text-muted' },
])
const wide = useMediaQuery(FRAME_QUERY.tablet)
const words = (key: string, description: string) => { const k = `shell.permissions.${key.replace(/^platform\./, '')}`; return te(k) ? t(k) : description }
const roleWord = (r: string) => (te(`roles.${r}`) ? t(`roles.${r}`) : r)
const roleColumns = computed<HqColumn[]>(() => [{ id: 'permission', label: t('staff.permission'), primary: true }, ...(roles.value?.roles ?? []).map((r) => ({ id: `role-${r}`, label: roleWord(r) }))])
const one = ref('')
watch(roles, (r) => { if (r && !one.value) one.value = r.roles.includes(session.staff.value?.role ?? '') ? session.staff.value!.role : r.roles[0]! }, { immediate: true })
const holds = computed(() => (roles.value?.permissions ?? []).filter((p) => p.roles[one.value]).length)
</script>

<template>
  <UiFrame :title="t('nav.staff')">
    <template #topbar><HqSub>{{ t('staff.subLong') }}</HqSub></template>
    <HqStrip tone="neutral" icon="shield">{{ t('staff.sub') }} <code class="font-mono text-caption break-words" dir="ltr">php artisan trik:staff grant|revoke|list</code> · {{ t('staff.needs2fa') }}</HqStrip>
    <div class="flex flex-col gap-4 px-gutter py-5">
      <HqCard :title="t('nav.staff')" :sub="staff ? num(staff.length) : undefined" flush>
        <div class="min-w-0">
          <HqTable :caption="t('nav.staff')" :columns="columns" :rows="staff ?? []" row-key="user_id" :stack-below="700" :current="session.staff.value?.id" :loading="status === 'pending'" :error="!!error" :skeleton-rows="3" class="md:rounded-none md:border-0">
            <template #phone="{ row }"><HqRow :title="row.name" :lines="[row.email, [row.note, `${t('states.staff.granted')}: ${day(row.granted_at)}`], `${t('users.lastActive')}: ${when(row.last_active_at)}`]"><template #lead><UiAvatar :id="row.user_id" :name="row.name ?? '–'" size="sm" /></template><template #end><span class="flex gap-1"><UiChip :tone="row.role === 'owner' ? 'info' : 'mute'">{{ roleWord(row.role) }}</UiChip><UiChip :tone="row.two_factor ? 'ok' : 'bad'">{{ row.two_factor ? t('states.twoFactor') : t('users.no2fa') }}</UiChip></span></template></HqRow></template>
            <template #cell-name="{ row }"><span class="inline-flex items-center gap-2.5"><UiAvatar :id="row.user_id" :name="row.name ?? '–'" size="sm" /><span><bdi class="font-semibold">{{ row.name ?? '–' }}</bdi><span v-if="row.user_id === session.staff.value?.id" class="font-normal text-muted"> {{ t('staff.you') }}</span><span v-if="row.note" class="block text-caption font-normal text-muted"><bdi>{{ row.note }}</bdi></span></span></span></template>
            <template #cell-email="{ row }"><bdi class="break-all" dir="ltr">{{ row.email ?? '–' }}</bdi></template>
            <template #cell-role="{ row }"><UiChip :tone="row.role === 'owner' ? 'info' : 'mute'">{{ roleWord(row.role) }}</UiChip></template>
            <template #cell-two_factor="{ row }"><UiChip :tone="row.two_factor ? 'ok' : 'bad'">{{ row.two_factor ? t('states.twoFactor') : t('users.no2fa') }}</UiChip></template>
            <template #cell-granted_at="{ row }">{{ day(row.granted_at) }}<span class="block text-caption"><bdi>{{ row.granted_by }}</bdi></span></template>
            <template #cell-last_active_at="{ row }">{{ when(row.last_active_at) }}</template>
            <template #empty><UiEmptyState icon="eye" :title="t('states.empty.staffTitle')" :body="t('states.empty.staffBody')" /></template>
            <template #error><UiErrorState :message="t('states.error.list')" :retrying="status === 'pending'" @retry="refresh()" /></template>
          </HqTable>
        </div>
      </HqCard>

      <HqCard :title="t('staff.roles')" :sub="t(wide ? 'staff.rolesSub' : 'staff.rolesPick')" flush>
        <UiErrorState v-if="rolesError" compact :message="t('states.error.list')" :retrying="rolesStatus === 'pending'" @retry="refreshRoles()" />
        <UiSkeletonRows v-else-if="!roles" shape="table" :rows="6" />
        <UiTable v-else-if="wide" :caption="t('staff.roles')" :columns="roleColumns" :rows="roles.permissions" row-key="key" stack class="md:rounded-none md:border-0">
          <template #cell-permission="{ row }"><span>{{ words(row.key, row.description) }}</span><span class="block"><HqCode :value="row.key" /></span></template>
          <template v-for="r in roles.roles" :key="r" #[`cell-role-${r}`]="{ row }"><UiIcon v-if="row.roles[r]" name="check" :size="16" class="text-success" :label="t('staff.may')" /><span v-else class="text-muted"><span aria-hidden="true">–</span><span class="sr-only">{{ t('staff.mayNot') }}</span></span></template>
        </UiTable>
        <div v-else class="p-3">
          <UiFilterChips v-model="one" :label="t('staff.roles')" :chips="roles.roles.map((r) => ({ id: r, label: roleWord(r) }))" />
          <p class="mt-2.5 text-caption text-muted">{{ t('staff.holds', { role: roleWord(one), n: num(holds), of: num(roles.permissions.length) }) }}</p>
          <ul class="mt-1.5 divide-y divide-line-soft"><li v-for="p in roles.permissions" :key="p.key" class="flex items-start justify-between gap-3 py-2.5" :class="p.roles[one] ? '' : 'text-muted'"><span class="min-w-0">{{ words(p.key, p.description) }}</span><UiIcon v-if="p.roles[one]" name="check" :size="16" class="mt-0.5 text-success" :label="t('staff.may')" /><span v-else><span aria-hidden="true">–</span><span class="sr-only">{{ t('staff.mayNot') }}</span></span></li></ul>
        </div>
      </HqCard>
    </div>
  </UiFrame>
</template>
